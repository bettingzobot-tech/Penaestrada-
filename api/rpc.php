<?php
// Funções do servidor (substitui os .rpc(...)): administrador e Ficha do Show.
if (!function_exists('db')) exit;
$fn = (string)($B['fn'] ?? ''); $P = (array)($B['args'] ?? []); $pdo = db();

if (in_array($fn, ['eh_admin', 'liberar_plano', 'revogar_plano'], true)) {
  $u = usuario(); $adm = eh_admin($u);
  if ($fn === 'eh_admin') sai(['data' => $adm]);
  if (!$adm) erro('sem permissao', 403);
  $em = strtolower(trim((string)($P['p_email'] ?? '')));
  if ($fn === 'revogar_plano') { $pdo->prepare('UPDATE perfis SET plano_ate=? WHERE LOWER(email)=?')->execute([agora(), $em]); sai(['data' => null]); }
  $dias = (int)($P['p_dias'] ?? 0); if ($dias < 1 || $dias > 3660) erro('dias invalidos');
  $s = $pdo->prepare('SELECT plano_ate FROM perfis WHERE LOWER(email)=?'); $s->execute([$em]); $r = $s->fetch();
  if (!$r) erro('cliente nao encontrado');
  $base = max(strtotime((string)($r['plano_ate'] ?: '1970-01-01')), time());
  $novo = gmdate('Y-m-d H:i:s', $base + $dias * 86400);
  $pdo->prepare('UPDATE perfis SET plano_ate=? WHERE LOWER(email)=?')->execute([$novo, $em]);
  sai(['data' => iso($novo)]);
}

// ---- Ficha do Show: o contratante entra só com o link (sem login) ----
if (!in_array($fn, ['ficha_ler', 'ficha_salvar'], true)) erro('Função desconhecida.', 404);
limite('ficha' . ip(), 240, 600);
$tok = (string)($P['p_token'] ?? ''); $pin = isset($P['p_pin']) ? (string)$P['p_pin'] : null;
if (strlen($tok) < 20 || strlen($tok) > 200) sai(['data' => ['erro' => 'invalido']]);
$h = hash('sha256', $tok);
function falha_pin(PDO $pdo, array $f): void {
  $n = (int)$f['tentativas'] + 1;
  $pdo->prepare('UPDATE fichas SET tentativas=?, bloqueio_ate=? WHERE id=?')->execute([$n >= 5 ? 0 : $n, $n >= 5 ? mais('+15 minutes') : $f['bloqueio_ate'], $f['id']]);
}
$pdo->beginTransaction();
$q = $pdo->prepare('SELECT * FROM fichas WHERE token_hash=?' . ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '')); $q->execute([$h]); $f = $q->fetch();
$fim = function (array $d) use ($pdo) { $pdo->commit(); sai(['data' => $d]); };
if (!$f || (int)$f['revogada'] || $f['expira'] < agora()) $fim(['erro' => 'invalido']);
if ($f['bloqueio_ate'] && $f['bloqueio_ate'] > agora()) $fim(['erro' => 'bloqueado']);
if ($f['pin_hash']) {
  if ($pin === null || !hash_equals((string)$f['pin_hash'], hash('sha256', $pin . $tok))) { if ($pin !== null) falha_pin($pdo, $f); $fim(['erro' => 'pin']); }
}
$js = fn($v) => objs(json_decode((string)$v, true) ?: []);
if ($fn === 'ficha_ler') {
  $pdo->prepare('UPDATE fichas SET contratante_visto=?, tentativas=0 WHERE id=?')->execute([agora(), $f['id']]);
  // nunca devolve: fin, coment, token, owner
  $fim(['titulo' => $f['titulo'], 'data' => $f['data'], 'cidade' => $f['cidade'], 'status' => $f['status'], 'resp' => $js($f['resp']), 'pend' => $js($f['pend']), 'expira' => iso($f['expira']), 'versao' => (int)$f['versao'], 'prazo' => $f['prazo']]);
}
$bl = (string)($P['p_bloco'] ?? '');
if (!preg_match('/^[a-z_]{1,30}$/', $bl)) $fim(['erro' => 'bloco']);
$dados = $P['p_dados'] ?? null;
if (!is_array($dados) || (array_values($dados) === $dados && $dados)) $fim(['erro' => 'tamanho']);
if (strlen(json_encode($dados)) > 100000) $fim(['erro' => 'tamanho']);
$resp = json_decode((string)$f['resp'], true) ?: []; $resp[$bl] = $dados === [] ? new stdClass() : $dados;
if (strlen(json_encode($resp)) > 600000) $fim(['erro' => 'tamanho']);
$npend = json_decode((string)$f['pend'], true) ?: [];
foreach (array_keys($npend) as $k) if (strpos((string)$k, $bl . '.') === 0) unset($npend[$k]);
foreach ((array)($P['p_pend'] ?? []) as $k => $v) if (strpos((string)$k, $bl . '.') === 0 && strlen((string)$k) < 80) $npend[$k] = $v;
$enviar = !empty($P['p_enviar']);
if ($f['status'] === 'confirmado') $novo = 'alterado'; elseif ($enviar) $novo = 'revisao'; elseif (in_array($f['status'], ['rascunho', 'enviado'], true)) $novo = 'preenchendo'; else $novo = $f['status'];
$pdo->prepare('UPDATE fichas SET resp=?, pend=?, status=?, versao=versao+?, atualizado=? WHERE id=?')
  ->execute([json_encode($resp, JSON_UNESCAPED_UNICODE), json_encode($npend ?: new stdClass(), JSON_UNESCAPED_UNICODE), $novo, $f['status'] === 'confirmado' ? 1 : 0, agora(), $f['id']]);
$pdo->prepare('INSERT INTO ficha_hist (ficha,quando,quem,bloco,resumo) VALUES (?,?,?,?,?)')->execute([$f['id'], agora(), 'contratante', $bl, json_encode(['status' => $novo, 'enviado' => $enviar, 'campos' => count($dados)])]);
$fim(['ok' => true, 'status' => $novo]);

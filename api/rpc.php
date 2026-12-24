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
  $s = $pdo->prepare('SELECT plano_ate FROM perfis WHERE LOWER(email)=?'); $s->execute([$em]); $r = um($s);
  if (!$r) erro('cliente nao encontrado');
  $base = max(strtotime((string)($r['plano_ate'] ?: '1970-01-01')), time());
  $novo = gmdate('Y-m-d H:i:s', $base + $dias * 86400);
  $pdo->prepare('UPDATE perfis SET plano_ate=? WHERE LOWER(email)=?')->execute([$novo, $em]);
  sai(['data' => iso($novo)]);
}

// ---- Indique e ganhe ----
if ($fn === 'lic_resgatar') {
  $u = usuario(); limite('licr:' . $u['id'], 10, 3600);
  $L = lic_verificar((string)($P['p_lic'] ?? '')); if (!$L) erro('Licença inválida. Copie de novo o texto inteiro que recebeu.');
  if (!empty($L['e']) && strtolower((string)$L['e']) !== strtolower((string)$u['email'])) erro('Esta licença foi emitida para outro e-mail. Entre com a conta certa.');
  if (!empty($L['a']) && (int)$L['a'] < time() * 1000) erro('Esta licença venceu antes de ser ativada. Peça uma nova.');
  $dias = min((int)$L['d'], 3660);
  $s = $pdo->prepare('SELECT plano_ate FROM perfis WHERE id=?'); $s->execute([$u['id']]); $r = um($s);
  if (!$r) erro('Complete o cadastro antes de ativar.');
  $pdo->beginTransaction(); // licença e prazo entram juntos: se um falhar, a licença não é gasta
  try { $pdo->prepare('INSERT INTO licencas_usadas (lic_id, user_id, dias, criado) VALUES (?, ?, ?, ?)')->execute([substr((string)$L['id'], 0, 80), $u['id'], $dias, agora()]); }
  catch (Throwable $e) { $pdo->rollBack(); erro('Esta licença já foi usada.', 409); }
  $base = max(strtotime((string)($r['plano_ate'] ?: '1970-01-01')), time());
  $novo = gmdate('Y-m-d H:i:s', $base + $dias * 86400);
  $pdo->prepare('UPDATE perfis SET plano_ate=? WHERE id=?')->execute([$novo, $u['id']]);
  $pdo->commit();
  sai(['data' => ['plano_ate' => iso($novo), 'dias' => $dias]]);
}
if ($fn === 'direito') {
  $u = usuario(); limite('dir:' . $u['id'], 60, 3600);
  $s = $pdo->prepare('SELECT teste_ate, plano_ate FROM perfis WHERE id=?'); $s->execute([$u['id']]); $r = um($s) ?: [];
  $agoraT = time();
  $dados = json_encode(['v' => 1, 'uid' => $u['id'], 'email' => strtolower((string)$u['email']), 'adm' => eh_admin($u), 'teste_ate' => iso($r['teste_ate'] ?? null), 'plano_ate' => iso($r['plano_ate'] ?? null), 'iat' => $agoraT, 'exp' => $agoraT + 7 * 86400], JSON_UNESCAPED_SLASHES);
  sai(['data' => ['p' => b64u($dados), 's' => b64u(assinar_raw($dados))]]);
}
if (in_array($fn, ['afil_meu', 'afil_lista', 'afil_confirmar', 'afil_pagar', 'afil_recusar', 'afil_taxa'], true)) {
  $u = usuario();
  if ($fn === 'afil_meu') {
    limite('afil' . $u['id'], 60, 600);
    $q = $pdo->prepare('SELECT codigo FROM afiliados WHERE user_id=?'); $q->execute([$u['id']]); $cod = umc($q);
    if (!$cod) {
      $al = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
      for ($t = 0; $t < 8 && !$cod; $t++) {
        $c = ''; for ($i = 0; $i < 8; $i++) $c .= $al[random_int(0, strlen($al) - 1)];
        try { $pdo->prepare('INSERT INTO afiliados (user_id,codigo,criado) VALUES (?,?,?)')->execute([$u['id'], $c, agora()]); $cod = $c; } catch (PDOException $e) { $q = $pdo->prepare('SELECT codigo FROM afiliados WHERE user_id=?'); $q->execute([$u['id']]); $cod = umc($q); }
      }
      if (!$cod) erro('Não foi possível criar o seu link. Tente de novo.', 500);
    }
    $q = $pdo->prepare('SELECT criado,status,comissao_cents FROM indicacoes WHERE indicador=? ORDER BY id DESC LIMIT 200'); $q->execute([$u['id']]); $it = $q->fetchAll();
    $r = ['indicados' => count($it), 'pagantes' => 0, 'a_receber_cents' => 0, 'recebido_cents' => 0]; $lista = [];
    foreach ($it as $x) {
      if ($x['status'] === 'a_pagar') { $r['pagantes']++; $r['a_receber_cents'] += (int)$x['comissao_cents']; }
      if ($x['status'] === 'pago') { $r['pagantes']++; $r['recebido_cents'] += (int)$x['comissao_cents']; }
      $lista[] = ['criado' => iso($x['criado']), 'status' => $x['status'], 'comissao_cents' => $x['comissao_cents'] === null ? null : (int)$x['comissao_cents']];
    }
    sai(['data' => ['codigo' => $cod, 'link' => site() . '/?ref=' . $cod, 'taxa' => afil_taxa()] + $r + ['itens' => $lista]]);
  }
  if (!eh_admin($u)) erro('sem permissao', 403);
  if ($fn === 'afil_taxa') {
    $t = (int)($P['p_taxa'] ?? 0); if ($t < 1 || $t > 50) erro('Informe uma taxa entre 1 e 50.');
    $pdo->prepare("DELETE FROM afil_config WHERE chave='taxa'")->execute();
    $pdo->prepare("INSERT INTO afil_config (chave,valor) VALUES ('taxa',?)")->execute([(string)$t]);
    sai(['data' => $t]);
  }
  if ($fn === 'afil_lista') {
    $q = $pdo->query('SELECT i.id,i.criado,i.status,i.valor_cents,i.taxa,i.comissao_cents,i.confirmado_em,i.pago_em,COALESCE(a.email,\'(conta excluída)\') AS indicador_email,COALESCE(b.email,\'(conta excluída)\') AS indicado_email FROM indicacoes i LEFT JOIN usuarios a ON a.id=i.indicador LEFT JOIN usuarios b ON b.id=i.indicado ORDER BY i.id DESC LIMIT 500');
    $o = [];
    foreach ($q->fetchAll() as $x) { foreach (['criado', 'confirmado_em', 'pago_em'] as $k) $x[$k] = iso($x[$k]); foreach (['valor_cents', 'taxa', 'comissao_cents', 'id'] as $k) if ($x[$k] !== null) $x[$k] = (int)$x[$k]; $o[] = $x; }
    sai(['data' => ['taxa' => afil_taxa(), 'itens' => $o]]);
  }
  $id = (int)($P['p_id'] ?? 0);
  $q = $pdo->prepare('SELECT * FROM indicacoes WHERE id=?'); $q->execute([$id]); $ind = um($q);
  if (!$ind) erro('indicacao nao encontrada');
  if ($fn === 'afil_confirmar') {
    if ($ind['status'] !== 'pendente') erro('Esta indicação já foi confirmada.');
    $vs = trim(preg_replace('/^R\$\s*/', '', (string)($P['p_valor'] ?? '')));
    if (!preg_match('/^\d{1,3}(\.\d{3})*(,\d{1,2})?$|^\d+([.,]\d{1,2})?$/', $vs)) erro('Valor inválido. Use por exemplo 99,00.');
    $vs = strpos($vs, ',') !== false ? str_replace(',', '.', str_replace('.', '', $vs)) : $vs;
    $v = round((float)$vs * 100); if ($v < 100 || $v > 5000000) erro('Valor inválido.');
    $tx = afil_taxa(); $com = (int)round($v * $tx / 100);
    $pdo->prepare("UPDATE indicacoes SET status='a_pagar', valor_cents=?, taxa=?, comissao_cents=?, confirmado_em=? WHERE id=? AND status='pendente'")->execute([(int)$v, $tx, $com, agora(), $id]);
    sai(['data' => ['comissao_cents' => $com]]);
  }
  if ($fn === 'afil_pagar') {
    if ($ind['status'] !== 'a_pagar') erro('Só dá para marcar como paga uma comissão a pagar.');
    $pdo->prepare("UPDATE indicacoes SET status='pago', pago_em=? WHERE id=? AND status='a_pagar'")->execute([agora(), $id]); sai(['data' => true]);
  }
  if ($ind['status'] === 'pago') erro('Esta comissão já foi paga.');
  $pdo->prepare("UPDATE indicacoes SET status='recusada' WHERE id=?")->execute([$id]); sai(['data' => true]);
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
$q = $pdo->prepare('SELECT * FROM fichas WHERE token_hash=?' . ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '')); $q->execute([$h]); $f = um($q);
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

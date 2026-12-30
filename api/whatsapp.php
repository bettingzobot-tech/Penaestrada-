<?php
// Avisos pelo WhatsApp sem custo, pela API oficial da Meta (Cloud API). A pessoa manda a primeira mensagem e isso
// abre 24 horas em que o sistema pode responder. A Meta dá 1.000 dessas respostas por mês, por número: o envio
// para sozinho em WA_TETO_MES, antes disso. Não usa modelos, que são pagos.
// Fica desligado até existirem as chaves WA_* no pne-config.php e WA_LIGADO valer true ou 'admin'.
if (!function_exists('db')) exit;
require_once __DIR__ . '/alertas.php';
require_once __DIR__ . '/contatos.php';

const WA_PARAR = '/^\W*(parar|pare|parem|sair|stop|cancelar|descadastrar|n[ãa]o quero( mais)?)\b/iu';
// erros em que tentar de novo não muda nada: número sem WhatsApp, pessoa que bloqueou, janela de 24 horas fechada
const WA_SEM_VOLTA = [131021, 131026, 131030, 131042, 131047, 131049, 131050, 131051, 100];
const WA_JANELA = 86400 - 300;
const WA_PESSOAS = 100; // por cronograma

function wa_c(string $k, $padrao = '') { return cfg()[$k] ?? $padrao; }
function wa_chaves(): bool { return wa_c('WA_NUMERO_ID') !== '' && wa_c('WA_CHAVE') !== '' && wa_c('WA_APP_SEGREDO') !== '' && wa_c('WA_FONE') !== ''; }
/** Vale para esta conta? Sem conta: vale para alguém? */
function wa_on(?string $user = null): bool {
  $l = wa_c('WA_LIGADO', false); if (!wa_chaves() || ($l !== true && $l !== 'admin')) return false;
  if ($l === true || $user === null) return true;
  static $adm = [];
  if (!isset($adm[$user])) { $s = db()->prepare('SELECT 1 FROM usuarios u JOIN admins a ON LOWER(a.email)=LOWER(u.email) WHERE u.id=?'); $s->execute([$user]); $adm[$user] = (bool)umc($s); }
  return $adm[$user];
}

function wa_teto(): int { return min(980, max(0, (int)wa_c('WA_TETO_MES', 950))); } // nunca passa das 1.000 grátis
/** Mensagens que contam no mês. No dia 1 ainda soma o mês anterior, porque o mês da Meta segue o fuso da conta. */
function wa_usadas(): int {
  $s = db()->prepare("SELECT COUNT(*) FROM wa_msgs WHERE criado>=? AND estado IN ('enviando','enviada','entregue','lida')"); $s->execute([gmdate('Y-m-01 00:00:00', time() - 86400)]); return (int)umc($s);
}

function wa_instalar(): void {
  $d = db(); eq_instalar(); ct_instalar();
  try { $d->query('SELECT 1 FROM wa_recebidas LIMIT 1'); return; } catch (Throwable $e) {}
  foreach ([
    'CREATE TABLE IF NOT EXISTS wa_pessoas (envio CHAR(36) NOT NULL, chave VARCHAR(16) NOT NULL, fone VARCHAR(16) NOT NULL, criado DATETIME NOT NULL, PRIMARY KEY (envio, chave))',
    'CREATE INDEX wa_pessoas_chave ON wa_pessoas (chave)',
    'CREATE TABLE IF NOT EXISTS wa_msgs (id CHAR(36) NOT NULL PRIMARY KEY, envio CHAR(36) NOT NULL, chave VARCHAR(16) NOT NULL, ref VARCHAR(40) NOT NULL, corpo TEXT NOT NULL, estado VARCHAR(10) NOT NULL, tentar INT NOT NULL, vence INT NOT NULL, vezes INT NOT NULL DEFAULT 0, wamid VARCHAR(180) NULL, erro INT NOT NULL DEFAULT 0, criado DATETIME NOT NULL)',
    'CREATE UNIQUE INDEX wa_msgs_uma ON wa_msgs (envio, chave, ref)',
    'CREATE INDEX wa_msgs_fila ON wa_msgs (estado, tentar)',
    'CREATE INDEX wa_msgs_wamid ON wa_msgs (wamid)',
    'CREATE INDEX wa_msgs_mes ON wa_msgs (criado)',
    'CREATE TABLE IF NOT EXISTS wa_recebidas (id CHAR(64) NOT NULL PRIMARY KEY, chave VARCHAR(16) NOT NULL, em INT NOT NULL)',
    'CREATE INDEX wa_recebidas_chave ON wa_recebidas (chave, em)',
  ] as $q) { try { $d->exec($q); } catch (Throwable $e) { if (!preg_match('/already exists|Duplicate key name/i', $e->getMessage())) throw $e; } }
}

/** O WhatsApp guarda parte dos números do Brasil sem o nono dígito: compara sempre sem ele. */
function wa_chave(string $fone): string {
  $n = preg_replace('/\D/', '', $fone) ?? '';
  return preg_match('/^(55\d\d)9(\d{8})$/', $n, $m) ? $m[1] . $m[2] : $n;
}

/** Até quando dá para escrever a esta pessoa: 24 horas depois da última mensagem dela. */
function wa_ate(string $chave): int { $s = db()->prepare('SELECT MAX(em) FROM wa_recebidas WHERE chave=?'); $s->execute([$chave]); return (int)umc($s) + WA_JANELA; }

/** Cancela o que ainda não saiu deste cronograma e esquece quem recebia. */
function wa_para_envio(string $envio): void {
  $d = db(); $d->prepare('DELETE FROM wa_pessoas WHERE envio=?')->execute([$envio]);
  $d->prepare("UPDATE wa_msgs SET estado='cancelada', corpo='' WHERE envio=? AND estado='fila'")->execute([$envio]);
}

function wa_corta(string $t, int $max = 1000): string { $t = trim($t); return mb_strlen($t) > $max ? rtrim(mb_substr($t, 0, $max - 1)) . '…' : $t; }
/** Texto com os botões que renovam as 24 horas e que param tudo. */
function wa_botoes(string $t): array {
  $b = fn($id, $n) => ['type' => 'reply', 'reply' => ['id' => $id, 'title' => $n]];
  return ['type' => 'interactive', 'interactive' => ['type' => 'button', 'body' => ['text' => wa_corta($t)], 'action' => ['buttons' => [$b('MAIS', 'Mais 24 horas'), $b('PARAR', 'Parar avisos')]]]];
}
function wa_texto(string $t): array { return ['type' => 'text', 'text' => ['body' => wa_corta($t, 3500), 'preview_url' => false]]; }

/** Põe uma mensagem na fila. A mesma nunca entra duas vezes para a mesma pessoa. */
function wa_poe(string $envio, string $chave, string $fone, string $ref, array $corpo, int $vence): bool {
  try {
    db()->prepare("INSERT INTO wa_msgs (id,envio,chave,ref,corpo,estado,tentar,vence,criado) VALUES (?,?,?,?,?,'fila',?,?,?)")
      ->execute([uuid(), $envio, $chave, $ref, json_encode(['to' => $fone] + $corpo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), time(), $vence, agora()]);
    return true;
  } catch (PDOException $e) { if (!preg_match('/unique|duplicate/i', $e->getMessage())) throw $e; return false; }
}
/** Quem recebe este cronograma e está dentro das 24 horas. */
function wa_abertas(string $envio): array {
  $s = db()->prepare('SELECT p.chave,p.fone FROM wa_pessoas p WHERE p.envio=? AND EXISTS (SELECT 1 FROM wa_recebidas r WHERE r.chave=p.chave AND r.em>?)'); $s->execute([$envio, time() - WA_JANELA]); return $s->fetchAll();
}
/** Um aviso da fila da equipe chegou na hora. */
function wa_do_disparo(array $x, array $f): void {
  if (!wa_on($f['user_id']) || ($x['tipo'] === 'antes' && wa_c('WA_NIVEL', 'principais') !== 'todos')) return;
  $ev = (int)$x['evento']; $falta = eq_falta($ev - time());
  $cab = ['saida' => '🚐 *Saída em ' . $falta . '*', 'antes' => '⏰ *Em ' . $falta . '*', 'mudou' => '🔁 *Horário mudou*'][$x['tipo']] ?? ''; if ($cab === '') return;
  $c = wa_botoes($cab . "\n" . $f['titulo'] . "\n\n" . str_replace('Toque para ver tudo.', 'Veja tudo no link da equipe.', $x['texto']));
  foreach (wa_abertas($f['id']) as $p) wa_poe($f['id'], $p['chave'], $p['fone'], 'd' . $x['id'], $c, $x['tipo'] === 'mudou' ? min($ev, time() + 43200) : $ev);
}
/** PDF atual do cronograma, uma vez por versão. Só a versão "todos": as outras podem ter dados que nem todos veem. */
function wa_pdf(array $f, array $pessoas): void {
  $s = db()->prepare("SELECT * FROM folhas WHERE user_id=? AND cron_id=? AND publico='todos' AND expira>?"); $s->execute([$f['user_id'], $f['cron_id'], agora()]); $a = um($s); if (!$a) return;
  $c = ['type' => 'document', 'document' => ['link' => site() . '/c/' . $a['token'], 'filename' => wa_corta($a['nome'], 100) . '.pdf', 'caption' => 'Cronograma: ' . $f['titulo']]];
  foreach ($pessoas as $p) wa_poe($f['id'], $p['chave'], $p['fone'], 'pdf' . substr(hash('sha256', $a['id'] . @hash_file('sha256', ct_arquivo($a['id']))), 0, 24), $c, time() + 43200);
}
/** O produtor refez o PDF: quem está recebendo ganha a versão nova. */
function wa_pdf_novo(string $user, string $cron): void {
  $s = db()->prepare('SELECT * FROM equipe_envios WHERE user_id=? AND cron_id=? AND cancelado=0'); $s->execute([$user, $cron]);
  foreach ($s->fetchAll() as $f) if (eq_vale($f)) wa_pdf($f, wa_abertas($f['id']));
}

/** Pedido para a API da Meta. Devolve [código HTTP, resposta]. */
function wa_pedido(array $corpos): array {
  $url = rtrim((string)wa_c('WA_BASE', 'https://graph.facebook.com'), '/') . '/' . wa_c('WA_VERSAO', 'v27.0') . '/' . rawurlencode((string)wa_c('WA_NUMERO_ID')) . '/messages';
  $m = curl_multi_init(); $hs = []; $o = [];
  foreach ($corpos as $k => $c) {
    $h = curl_init($url);
    curl_setopt_array($h, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode(['messaging_product' => 'whatsapp', 'recipient_type' => 'individual'] + $c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 6, CURLOPT_TIMEOUT => 20, CURLOPT_FOLLOWLOCATION => false,
      CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . wa_c('WA_CHAVE'), 'Expect:']]);
    curl_multi_add_handle($m, $h); $hs[$k] = $h;
  }
  do { $st = curl_multi_exec($m, $vivos); if ($vivos) curl_multi_select($m, 1); } while ($vivos && $st === CURLM_OK);
  foreach ($hs as $k => $h) { $o[$k] = [(int)curl_getinfo($h, CURLINFO_RESPONSE_CODE), json_decode((string)curl_multi_getcontent($h), true) ?: []]; curl_multi_remove_handle($m, $h); curl_close($h); }
  curl_multi_close($m); return $o;
}

/** Manda o que está na fila. Roda no cron e logo depois de alguém escrever. */
function wa_despacha(int $max = 400): array {
  $d = db(); $r = ['ok' => 0, 'falha' => 0]; if (!wa_on()) return $r;
  // ficou no meio do caminho (o servidor caiu): pode já ter saído, então não repete
  $d->prepare("UPDATE wa_msgs SET estado='enviada', corpo='' WHERE estado='enviando' AND tentar<?")->execute([time() - 300]);
  $d->prepare("UPDATE wa_msgs SET estado='vencida', corpo='' WHERE estado='fila' AND vence<=?")->execute([time() + 20]);
  $s = $d->prepare("SELECT * FROM wa_msgs WHERE estado='fila' AND tentar<=? ORDER BY vence LIMIT " . $max); $s->execute([time()]);
  $fim = $d->prepare('UPDATE wa_msgs SET estado=?, erro=?, corpo=? WHERE id=?'); $teto = wa_teto();
  foreach (array_chunk($s->fetchAll(), 40) as $lote) {
    $vai = [];
    foreach ($lote as $x) {
      $q = $d->prepare("UPDATE wa_msgs SET estado='enviando', tentar=?, vezes=vezes+1 WHERE id=? AND estado='fila'"); $q->execute([time(), $x['id']]);
      if (!$q->rowCount()) continue; // outra execução pegou
      if (wa_ate($x['chave']) < time()) { $fim->execute(['vencida', 131047, '', $x['id']]); continue; }
      if ($x['envio'] !== '') {
        $q = $d->prepare('SELECT e.* FROM equipe_envios e JOIN wa_pessoas p ON p.envio=e.id WHERE e.id=? AND p.chave=?'); $q->execute([$x['envio'], $x['chave']]); $f = um($q);
        if (!$f || !eq_vale($f) || !wa_on($f['user_id'])) { $fim->execute(['cancelada', 0, '', $x['id']]); continue; }
      }
      // conta também a que está saindo agora. A confirmação de quem pediu para parar sai sempre
      if (wa_usadas() > $teto && $x['ref'] !== 'parou') { $fim->execute(['falhou', 1, '', $x['id']]); $r['falha']++; error_log('pne whatsapp: chegou ao limite grátis do mês'); continue; }
      $vai[$x['id']] = $x;
    }
    foreach ($vai ? wa_pedido(array_map(fn($x) => json_decode($x['corpo'], true) ?: [], $vai)) : [] as $id => [$cod, $j]) {
      $x = $vai[$id]; $w = (string)($j['messages'][0]['id'] ?? '');
      if ($cod >= 200 && $cod < 300 && $w !== '') { $d->prepare("UPDATE wa_msgs SET estado='enviada', wamid=?, erro=0, corpo='' WHERE id=?")->execute([$w, $id]); $r['ok']++; continue; }
      $e = (int)($j['error']['code'] ?? 0); error_log('pne whatsapp: http ' . $cod . ' erro ' . $e); // sem telefone nem texto
      $espera = [1 => 60, 2 => 180, 3 => 600][(int)$x['vezes'] + 1] ?? 0;
      if ($espera && !in_array($e, WA_SEM_VOLTA, true)) $d->prepare("UPDATE wa_msgs SET estado='fila', tentar=?, erro=? WHERE id=?")->execute([time() + $espera, $e, $id]);
      else { $fim->execute(['falhou', $e, '', $id]); $r['falha']++; }
    }
  }
  return $r;
}

/** Pedidos do app: quem está recebendo este cronograma e quanto do mês já foi. */
function wa_atende(array $B): void {
  $u = usuario(); $d = db(); limite('wa' . $u['id'], 200, 600);
  if (!wa_on($u['id'])) sai(['data' => null]);
  $s = $d->prepare('SELECT * FROM equipe_envios WHERE user_id=? AND cron_id=? AND cancelado=0 ORDER BY criado DESC'); $s->execute([$u['id'], (string)($B['cron'] ?? '')]); $f = um($s); $l = [];
  if ($f && eq_vale($f)) { $s = $d->prepare('SELECT chave FROM wa_pessoas WHERE envio=?'); $s->execute([$f['id']]); foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $k) $l[$k] = wa_ate($k); }
  $s = $d->prepare('SELECT id,fone FROM contatos WHERE user_id=?'); $s->execute([$u['id']]); $c = [];
  foreach ($s->fetchAll() as $x) if (isset($l[wa_chave($x['fone'])])) $c[$x['id']] = $l[wa_chave($x['fone'])];
  $ag = time();
  sai(['data' => ['agora' => count(array_filter($l, fn($t) => $t > $ag)), 'total' => count($l), 'contatos' => (object)$c, 'usadas' => wa_usadas(), 'teto' => wa_teto(), 'todos' => wa_c('WA_NIVEL', 'principais') === 'todos']]);
}
/** Número e texto do botão da página da equipe, ou nulo quando desligado ou sem saldo grátis. */
function wa_botao(array $f): ?string {
  if (!wa_on($f['user_id'])) return null; wa_instalar(); if (wa_usadas() >= wa_teto()) return null;
  return 'https://wa.me/' . preg_replace('/\D/', '', (string)wa_c('WA_FONE')) . '?text=' . rawurlencode('Quero receber os horários aqui. Código: ' . $f['token']);
}

/** Chamadas da Meta: conferência do endereço, mensagens recebidas e situação de cada envio. */
function wa_webhook(string $raw): void {
  header('Cache-Control: no-store'); $seg = (string)wa_c('WA_APP_SEGREDO'); $ver = (string)wa_c('WA_VERIFICA');
  if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if ($ver !== '' && ($_GET['hub_mode'] ?? '') === 'subscribe' && hash_equals($ver, (string)($_GET['hub_verify_token'] ?? ''))) { header('Content-Type: text/plain'); echo preg_replace('/[^A-Za-z0-9_.-]/', '', (string)($_GET['hub_challenge'] ?? '')); exit; }
    http_response_code(403); exit;
  }
  $ass = (string)($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '');
  if ($seg === '' || !hash_equals('sha256=' . hash_hmac('sha256', $raw, $seg), $ass)) { http_response_code(403); exit; }
  wa_instalar(); $d = db(); $chegou = false; $j = json_decode($raw, true) ?: [];
  foreach ((array)($j['entry'] ?? []) as $en) foreach ((array)($en['changes'] ?? []) as $ch) {
    $v = (array)($ch['value'] ?? []); if ((string)($v['metadata']['phone_number_id'] ?? '') !== (string)wa_c('WA_NUMERO_ID')) continue;
    foreach ((array)($v['statuses'] ?? []) as $s) {
      $id = (string)($s['id'] ?? ''); $e = (string)($s['status'] ?? ''); $cod = (int)($s['errors'][0]['code'] ?? 0);
      // só avança: "entregue" que chega depois de "lida" não volta atrás
      if ($e === 'delivered') $d->prepare("UPDATE wa_msgs SET estado='entregue' WHERE wamid=? AND estado='enviada'")->execute([$id]);
      elseif ($e === 'read') $d->prepare("UPDATE wa_msgs SET estado='lida' WHERE wamid=? AND estado IN ('enviada','entregue')")->execute([$id]);
      elseif ($e === 'failed') { $d->prepare("UPDATE wa_msgs SET estado='falhou', erro=? WHERE wamid=? AND estado='enviada'")->execute([$cod, $id]); error_log('pne whatsapp: não entregue, erro ' . $cod); }
    }
    foreach ((array)($v['messages'] ?? []) as $m) { wa_recebe((array)$m); $chegou = true; }
  }
  if ($chegou) wa_despacha(30); // a resposta sai na hora
  http_response_code(200); echo 'ok'; exit;
}
/** Manda o PDF, os próximos horários e a confirmação. */
function wa_boas_vindas(array $f, string $k, string $de): bool {
  $p = [['chave' => $k, 'fone' => $de]]; $ag = time(); wa_pdf($f, $p); $l = []; $dia = '';
  foreach (json_decode($f['eventos'], true) ?: [] as $e) if ($e['t'] > $ag && $e['t'] <= $ag + 86400) { if ($e['d'] !== $dia) $l[] = '*' . ($dia = $e['d']) . '*'; $l[] = eq_lugar($e) . ' ' . $e['x']; }
  $sai = wa_c('WA_NIVEL', 'principais') === 'todos' ? 'antes de cada saída, 5 minutos antes de cada horário e quando algo mudar' : 'antes de cada saída e quando algo mudar';
  $t = '*' . $f['titulo'] . "*\n" . ($l ? "Próximas 24 horas:\n" . wa_corta(implode("\n", $l), 640) : 'Nenhum horário nas próximas 24 horas.') . "\n\nAté amanhã neste horário você recebe um aviso " . $sai . '. Para continuar depois, toque em Mais 24 horas. Um aviso pode falhar: confira com a produção.';
  return wa_poe($f['id'], $k, $de, 'res' . intdiv($ag, 21600), wa_botoes($t), $ag + 3600); // no máximo um a cada 6 horas
}
function wa_recebe(array $m): void {
  $d = db(); $de = preg_replace('/\D/', '', (string)($m['from'] ?? '')) ?? ''; if ($de === '' || strlen($de) > 16) return; $k = wa_chave($de); $ag = time();
  $s = $d->prepare('SELECT COUNT(*) FROM wa_recebidas WHERE chave=? AND em>?'); $s->execute([$k, $ag - 86400]); $jaFalou = (int)umc($s);
  // a Meta repete a chamada quando não recebe resposta
  try { $d->prepare('INSERT INTO wa_recebidas (id,chave,em) VALUES (?,?,?)')->execute([hash('sha256', (string)($m['id'] ?? '')), $k, $ag]); } catch (PDOException $e) { return; }
  $id = (string)($m['interactive']['button_reply']['id'] ?? ''); $t = trim((string)($m['text']['body'] ?? $m['interactive']['button_reply']['title'] ?? ''));
  $diz = fn(string $x, string $ref) => wa_poe('', $k, $de, $ref, wa_texto($x), $ag + 3600);
  if ($id === 'PARAR' || preg_match(WA_PARAR, $t)) { // vale para todos os cronogramas
    $d->prepare("UPDATE wa_msgs SET estado='cancelada', corpo='' WHERE estado='fila' AND chave=?")->execute([$k]);
    $d->prepare('DELETE FROM wa_pessoas WHERE chave=?')->execute([$k]);
    $d->prepare("DELETE FROM wa_msgs WHERE envio='' AND chave=? AND ref='parou' AND criado<?")->execute([$k, mais('-1 days')]);
    $diz('Pronto. Você não recebe mais avisos por aqui. Para voltar, toque no botão do WhatsApp no link da sua equipe.', 'parou'); return;
  }
  if ($jaFalou > 60) return; // alguém testando a paciência do número
  if (preg_match('/(?<![A-Za-z0-9_-])[A-Za-z0-9_-]{24}(?![A-Za-z0-9_-])/', $t, $x)) {
    $f = eq_pelo_link($x[0]);
    if (!$f || !wa_on($f['user_id'])) { $diz('Este link não vale mais. Peça o atual à sua produção.', 'velho' . intdiv($ag, 21600)); return; }
    $s = $d->prepare('SELECT COUNT(*) FROM wa_pessoas WHERE envio=? AND chave<>?'); $s->execute([$f['id'], $k]);
    if ((int)umc($s) >= WA_PESSOAS) { $diz('Este cronograma já chegou ao limite de pessoas pelo WhatsApp. Use os avisos ou a agenda no link da equipe.', 'cheio' . intdiv($ag, 21600)); return; }
    $d->prepare('DELETE FROM wa_pessoas WHERE envio=? AND chave=?')->execute([$f['id'], $k]);
    $d->prepare('INSERT INTO wa_pessoas (envio,chave,fone,criado) VALUES (?,?,?,?)')->execute([$f['id'], $k, $de, agora()]);
    wa_boas_vindas($f, $k, $de); return;
  }
  // qualquer mensagem de quem já recebe renova as 24 horas
  $s = $d->prepare('SELECT e.* FROM wa_pessoas p JOIN equipe_envios e ON e.id=p.envio WHERE p.chave=?'); $s->execute([$k]); $tem = false; $novo = false;
  foreach ($s->fetchAll() as $f) if (eq_vale($f) && wa_on($f['user_id'])) { $tem = true; if (wa_boas_vindas($f, $k, $de)) $novo = true; }
  if ($tem) { if ($id === 'MAIS' && !$novo) $diz('Certo. Você recebe os avisos por mais 24 horas.', 'mais' . intdiv($ag, 21600)); return; }
  if (!$jaFalou) $diz('Este número só envia cronogramas e avisos do Pé na Estrada. Para receber os seus, toque no botão do WhatsApp no link que a sua produção mandou. Para outros assuntos, escreva para ' . wa_c('EMAIL_DE', 'contato@penaestrada.online') . '.', 'oi' . intdiv($ag, 21600));
}
function wa_limpa(): void {
  $d = db(); $d->prepare('DELETE FROM wa_recebidas WHERE em<?')->execute([time() - 9 * 86400]);
  $d->prepare('DELETE FROM wa_msgs WHERE criado<?')->execute([mais('-40 days')]);
  $d->prepare('DELETE FROM wa_pessoas WHERE envio NOT IN (SELECT id FROM equipe_envios WHERE cancelado=0 AND expira>=?)')->execute([agora()]);
}

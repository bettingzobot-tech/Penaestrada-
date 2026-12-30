<?php
// Avisos de horário para a equipe: o produtor cria um link do cronograma pronto e cada pessoa liga
// os avisos no próprio celular. Quem dispara os avisos na hora certa é o disparo.php (tarefa agendada).
if (!function_exists('db')) exit;

const EQ_SO_ADMIN = false; // true: só o administrador cria links novos.
const EQ_MAX_EVENTOS = 400;
const EQ_MAX_CELULARES = 300;
const EQ_ANTES = 300; // segundos antes de cada horário

function eq_instalar(): void {
  $d = db();
  try { $d->query('SELECT 1 FROM equipe_disparos LIMIT 1'); return; } catch (Throwable $e) {}
  $ai = $d->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? 'AUTOINCREMENT' : 'AUTO_INCREMENT';
  foreach ([
    'CREATE TABLE IF NOT EXISTS equipe_chave (id INT NOT NULL PRIMARY KEY, pem TEXT NOT NULL)',
    'CREATE TABLE IF NOT EXISTS equipe_envios (id CHAR(36) NOT NULL PRIMARY KEY, user_id CHAR(36) NOT NULL, cron_id VARCHAR(40) NOT NULL, token VARCHAR(40) NOT NULL UNIQUE, titulo VARCHAR(140) NOT NULL, antes INT NOT NULL, eventos LONGTEXT NOT NULL, hoteis TEXT NOT NULL, rev INT NOT NULL DEFAULT 1, cancelado TINYINT NOT NULL DEFAULT 0, expira DATETIME NOT NULL, criado DATETIME NOT NULL, atualizado DATETIME NOT NULL)',
    'CREATE INDEX equipe_envios_dono ON equipe_envios (user_id, cron_id)',
    'CREATE TABLE IF NOT EXISTS equipe_celulares (id CHAR(64) NOT NULL PRIMARY KEY, envio CHAR(36) NOT NULL, endereco TEXT NOT NULL, p256dh VARCHAR(120) NOT NULL, auth VARCHAR(40) NOT NULL, criado DATETIME NOT NULL)',
    'CREATE INDEX equipe_celulares_envio ON equipe_celulares (envio)',
    'CREATE TABLE IF NOT EXISTS equipe_disparos (id INTEGER PRIMARY KEY ' . $ai . ', envio CHAR(36) NOT NULL, tipo VARCHAR(8) NOT NULL, quando INT NOT NULL, evento INT NOT NULL, texto TEXT NOT NULL, feito TINYINT NOT NULL DEFAULT 0)',
    'CREATE INDEX equipe_disparos_fila ON equipe_disparos (feito, quando)',
  ] as $q) { try { $d->exec($q); } catch (Throwable $e) { if (!preg_match('/already exists|Duplicate key name/i', $e->getMessage())) throw $e; } }
}

// ---- Envio do aviso para o celular (Web Push: RFC 8030, 8291 e 8292) ----
function eq_chave() {
  static $k = null; if ($k) return $k; $d = db();
  $s = $d->query('SELECT pem FROM equipe_chave WHERE id=1'); $pem = umc($s);
  if (!$pem) {
    $n = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    if (!$n || !openssl_pkey_export($n, $pem)) throw new RuntimeException('openssl sem suporte a EC');
    try { $d->prepare('INSERT INTO equipe_chave (id,pem) VALUES (1,?)')->execute([$pem]); }
    catch (PDOException $e) { $s = $d->query('SELECT pem FROM equipe_chave WHERE id=1'); $pem = umc($s); }
  }
  return $k = openssl_pkey_get_private($pem);
}
function eq_ponto($chave): string {
  $e = openssl_pkey_get_details($chave)['ec'];
  return "\x04" . str_pad($e['x'], 32, "\0", STR_PAD_LEFT) . str_pad($e['y'], 32, "\0", STR_PAD_LEFT);
}
function eq_publica(): string { return b64u(eq_ponto(eq_chave())); }
function eq_jwt(string $endereco): string {
  static $prontos = [];
  $p = parse_url($endereco); $aud = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
  if (isset($prontos[$aud])) return $prontos[$aud];
  $dados = b64u('{"typ":"JWT","alg":"ES256"}') . '.' . b64u(json_encode(['aud' => $aud, 'exp' => time() + 43200, 'sub' => 'mailto:' . (cfg()['EMAIL_DE'] ?? 'contato@penaestrada.online')], JSON_UNESCAPED_SLASHES));
  openssl_sign($dados, $der, eq_chave(), OPENSSL_ALGO_SHA256);
  $rl = ord($der[3]); $r = substr($der, 4, $rl); $s = substr($der, 6 + $rl, ord($der[5 + $rl]));
  $f = fn($v) => str_pad(ltrim($v, "\0"), 32, "\0", STR_PAD_LEFT);
  return $prontos[$aud] = $dados . '.' . b64u($f($r) . $f($s));
}
function eq_cifra(string $texto, string $p256dh, string $auth, $efemera = null, ?string $sal = null): string {
  $dele = b64u_dec($p256dh); $seg = b64u_dec($auth);
  $spki = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $dele;
  $pub = openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n");
  $meu = $efemera ?: openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
  $comum = $pub && $meu ? openssl_pkey_derive($pub, $meu, 32) : false;
  if ($comum === false) throw new RuntimeException('chave do celular inválida');
  $comum = str_pad($comum, 32, "\0", STR_PAD_LEFT); $ponto = eq_ponto($meu); $sal = $sal ?? random_bytes(16);
  $h = fn($dado, $chave) => hash_hmac('sha256', $dado, $chave, true);
  $ikm = $h("WebPush: info\0" . $dele . $ponto . "\x01", $h($comum, $seg));
  $prk = $h($ikm, $sal);
  $cek = substr($h("Content-Encoding: aes128gcm\0\x01", $prk), 0, 16); $nonce = substr($h("Content-Encoding: nonce\0\x01", $prk), 0, 12);
  $c = openssl_encrypt($texto . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
  return $sal . pack('N', 4096) . chr(65) . $ponto . $c . $tag;
}
// Só os serviços de aviso dos navegadores: o endereço vem do celular e o servidor não pode visitar qualquer lugar.
function eq_endereco_ok(string $u): bool {
  if (strlen($u) > 1200) return false;
  $p = parse_url($u); $h = strtolower((string)($p['host'] ?? ''));
  if (isset($p['user']) || isset($p['pass'])) return false;
  if (!empty(cfg()['PUSH_TESTE']) && strpos($u, cfg()['PUSH_TESTE']) === 0) return true;
  return ($p['scheme'] ?? '') === 'https' && !isset($p['port']) && (bool)preg_match('/^(fcm\.googleapis\.com|([a-z0-9-]+\.)*push\.apple\.com|([a-z0-9-]+\.)*push\.services\.mozilla\.com|([a-z0-9-]+\.)*notify\.windows\.com)$/', $h);
}
/** Manda o mesmo aviso para vários celulares. ttl: segundos em que ainda faz sentido entregar. */
function eq_manda(array $celulares, array $aviso, int $ttl): int {
  $json = json_encode($aviso, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE); $ok = 0; $sumiu = [];
  for ($vez = 0; $vez < 2 && $celulares; $vez++) {
    $falhou = [];
    foreach (array_chunk($celulares, 40) as $lote) {
      $m = curl_multi_init(); $hs = [];
      foreach ($lote as $c) {
        try { $corpo = eq_cifra($json, $c['p256dh'], $c['auth']); } catch (Throwable $e) { $sumiu[] = $c['id']; continue; }
        $h = curl_init($c['endereco']);
        curl_setopt_array($h, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $corpo, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 6, CURLOPT_TIMEOUT => 12, CURLOPT_FOLLOWLOCATION => false,
          CURLOPT_HTTPHEADER => ['Content-Type: application/octet-stream', 'Content-Encoding: aes128gcm', 'TTL: ' . max(0, $ttl), 'Urgency: high', 'Authorization: vapid t=' . eq_jwt($c['endereco']) . ', k=' . eq_publica(), 'Expect:']]);
        curl_multi_add_handle($m, $h); $hs[] = [$h, $c];
      }
      do { $st = curl_multi_exec($m, $vivos); if ($vivos) curl_multi_select($m, 1); } while ($vivos && $st === CURLM_OK);
      foreach ($hs as [$h, $c]) {
        $cod = (int)curl_getinfo($h, CURLINFO_RESPONSE_CODE);
        if ($cod >= 200 && $cod < 300) $ok++;
        elseif ($cod === 404 || $cod === 410) $sumiu[] = $c['id'];
        elseif ($cod === 0 || $cod === 429 || $cod >= 500) $falhou[] = $c;
        else error_log('pne aviso: ' . $cod . ' ' . substr((string)curl_multi_getcontent($h), 0, 200));
        curl_multi_remove_handle($m, $h); curl_close($h);
      }
      curl_multi_close($m);
    }
    $celulares = $falhou; if ($falhou && !$vez) sleep(2);
  }
  if ($celulares) error_log('pne aviso: ' . count($celulares) . ' celular(es) sem resposta');
  foreach ($sumiu as $id) db()->prepare('DELETE FROM equipe_celulares WHERE id=?')->execute([$id]);
  return $ok;
}

// ---- Montagem da fila ----
function eq_falta(int $seg): string {
  $m = (int)round($seg / 60); if ($m < 1) return 'agora'; if ($m < 60) return $m . ' min';
  $h = intdiv($m, 60); $r = $m % 60; return $h . ($h === 1 ? ' hora' : ' horas') . ($r ? ' e ' . $r . ' min' : '');
}
function eq_lugar(array $e): string { return $e['h'] . (($e['z'] ?? '') !== '' ? ' (' . $e['z'] . ')' : ''); }
/** Refaz a fila do envio a partir de agora. O que estava marcado antes sai: aviso velho não pode tocar. */
function eq_fila(string $envio, array $ev, int $antes): void {
  $d = db(); $ag = time();
  $d->prepare('DELETE FROM equipe_disparos WHERE envio=? AND feito=0')->execute([$envio]);
  $q = $d->prepare('INSERT INTO equipe_disparos (envio,tipo,quando,evento,texto) VALUES (?,?,?,?,?)');
  foreach ($ev as $e) if (!empty($e['s']) && $e['t'] - $antes > $ag) $q->execute([$envio, 'saida', $e['t'] - $antes, $e['t'], eq_lugar($e) . ' · ' . $e['x']]);
  // horários com até 5 minutos entre si viram um aviso só, com a hora de cada um
  $n = count($ev);
  for ($i = 0; $i < $n; $i = $j) {
    $l = []; for ($j = $i; $j < $n && $ev[$j]['t'] - $ev[$i]['t'] <= 300; $j++) $l[] = eq_lugar($ev[$j]) . ' · ' . $ev[$j]['x'];
    if ($ev[$i]['t'] - EQ_ANTES > $ag) $q->execute([$envio, 'antes', $ev[$i]['t'] - EQ_ANTES, $ev[$i]['t'], implode("\n", $l)]);
  }
}
/** Diz o que mudou entre duas versões, só do que ainda vai acontecer. */
function eq_mudancas(array $velho, array $novo): array {
  $ag = time(); $o = []; $k = fn($e) => mb_strtolower($e['c'] . '|' . $e['x']); $antes = [];
  foreach ($velho as $e) $antes[$k($e)][] = $e;
  foreach ($novo as $e) {
    $v = isset($antes[$k($e)]) ? array_shift($antes[$k($e)]) : null;
    if ($e['t'] < $ag && (!$v || $v['t'] < $ag)) continue;
    if (!$v) $o[] = 'Novo: ' . $e['d'] . ' ' . eq_lugar($e) . ' · ' . $e['x'];
    elseif ($v['t'] !== $e['t'] || $v['h'] !== $e['h']) $o[] = $e['x'] . ': era ' . ($v['d'] !== $e['d'] ? $v['d'] . ' ' : '') . $v['h'] . ', agora ' . ($v['d'] !== $e['d'] ? $e['d'] . ' ' : '') . eq_lugar($e);
  }
  foreach ($antes as $l) foreach ($l as $e) if ($e['t'] >= $ag) $o[] = 'Saiu do cronograma: ' . $e['d'] . ' ' . $e['h'] . ' · ' . $e['x'];
  return $o;
}
/** Confere o que veio do app e devolve em ordem de horário. */
function eq_eventos($l): array {
  if (!is_array($l) || !$l) erro('Nenhum horário para avisar.');
  if (count($l) > EQ_MAX_EVENTOS) erro('São horários demais para um cronograma só.');
  $o = []; $t1 = fn($v, $n) => mb_substr(trim(preg_replace('/\s+/u', ' ', is_string($v) ? $v : '') ?? ''), 0, $n);
  foreach ($l as $e) {
    $t = (int)($e['t'] ?? 0); $h = $t1($e['h'] ?? '', 5); $x = $t1($e['x'] ?? '', 160);
    if ($t < time() - 400 * 86400 || $t > time() + 800 * 86400 || !preg_match('/^\d\d:\d\d$/', $h) || $x === '') erro('Há um horário que não entendi. Confira a lista.');
    $o[] = ['t' => $t, 'h' => $h, 'd' => $t1($e['d'] ?? '', 12), 'x' => $x, 'c' => $t1($e['c'] ?? '', 80), 'z' => $t1($e['z'] ?? '', 40), 's' => empty($e['s']) ? 0 : 1];
  }
  usort($o, fn($a, $b) => $a['t'] <=> $b['t']);
  return $o;
}
/** Envio que ainda vale: não cancelado, não vencido e com o cronograma ainda na conta. */
function eq_vale(array $f): bool {
  if ((int)$f['cancelado'] || $f['expira'] < agora()) return false;
  $s = db()->prepare('SELECT apagado FROM cronogramas WHERE user_id=? AND id=?'); $s->execute([$f['user_id'], $f['cron_id']]);
  return !(int)umc($s);
}

/** Hotel de cada show, para a página da equipe. */
function eq_hoteis($l): array {
  $o = []; $t1 = fn($v, $n) => mb_substr(trim(preg_replace('/\s+/u', ' ', is_string($v) ? $v : '') ?? ''), 0, $n);
  foreach (is_array($l) ? array_slice($l, 0, 60) : [] as $e) if (is_array($e) && $t1($e['hotel'] ?? '', 120) !== '') $o[] = ['data' => $t1($e['data'] ?? '', 12), 'cidade' => $t1($e['cidade'] ?? '', 80), 'hotel' => $t1($e['hotel'], 120), 'endereco' => $t1($e['endereco'] ?? '', 200)];
  return $o;
}
/** Envio que este link abre, ou null se o link não vale. */
function eq_pelo_link(string $t): ?array {
  if (!preg_match('/^[A-Za-z0-9_-]{24}$/', $t)) return null;
  $s = db()->prepare('SELECT * FROM equipe_envios WHERE token=?'); $s->execute([$t]); $f = um($s);
  return $f && eq_vale($f) ? $f : null;
}

/** Agenda do celular (iCalendar, RFC 5545): cada horário com lembrete. Assinada, o celular busca de novo sozinho. */
function eq_agenda(string $t, bool $baixar): void {
  limite('agenda' . ip(), 300, 600);
  $s = db()->prepare('SELECT * FROM equipe_envios WHERE token=?'); $s->execute([$t]); $f = preg_match('/^[A-Za-z0-9_-]{24}$/', $t) ? um($s) : null;
  if (!$f) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); echo 'Este link não vale mais.'; exit; }
  $ev = eq_vale($f) ? (json_decode($f['eventos'], true) ?: []) : []; // cancelado: agenda vazia, para os horários saírem do celular
  $x = fn(string $v) => str_replace(["\\", ';', ',', "\r", "\n"], ["\\\\", '\\;', '\\,', '', '\\n'], $v);
  $u = fn(int $q) => gmdate('Ymd\THis\Z', $q); $link = site() . '/equipe.html?t=' . $t; $rep = [];
  $l = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Pe na Estrada//Agenda da equipe//PT', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH', 'X-WR-CALNAME:' . $x($f['titulo']), 'REFRESH-INTERVAL;VALUE=DURATION:PT1H', 'X-PUBLISHED-TTL:PT1H'];
  foreach ($ev as $e) {
    // o mesmo horário continua sendo o mesmo compromisso quando só a hora muda
    $k = mb_strtolower($e['c'] . '|' . $e['x']); $n = $rep[$k] = ($rep[$k] ?? 0) + 1;
    array_push($l, 'BEGIN:VEVENT', 'UID:' . substr(hash('sha256', $f['id'] . '|' . $k . '|' . $n), 0, 32) . '@penaestrada.online', 'SEQUENCE:' . (int)$f['rev'], 'DTSTAMP:' . $u(strtotime($f['atualizado'] . ' UTC')), 'DTSTART:' . $u((int)$e['t']), 'DTEND:' . $u((int)$e['t'] + 900), 'SUMMARY:' . $x($e['x']), 'TRANSP:TRANSPARENT');
    if ($e['c'] !== '') $l[] = 'LOCATION:' . $x($e['c']);
    $l[] = 'DESCRIPTION:' . $x($f['titulo'] . "\n" . $e['d'] . ', ' . eq_lugar($e) . "\nHorário sujeito a alteração. Confira: " . $link);
    foreach (array_unique(array_merge([EQ_ANTES], empty($e['s']) ? [] : [(int)$f['antes']])) as $seg) array_push($l, 'BEGIN:VALARM', 'ACTION:DISPLAY', 'DESCRIPTION:' . $x($e['x']), 'TRIGGER:-PT' . intdiv($seg, 60) . 'M', 'END:VALARM');
    $l[] = 'END:VEVENT';
  }
  $l[] = 'END:VCALENDAR'; $o = '';
  foreach ($l as $r) { // linhas de até 75 bytes, sem partir uma letra ao meio
    while (strlen($r) > 74) { $p = mb_strcut($r, 0, 73, 'UTF-8'); $o .= $p . "\r\n"; $r = ' ' . substr($r, strlen($p)); }
    $o .= $r . "\r\n";
  }
  header('Content-Type: text/calendar; charset=utf-8'); header('Cache-Control: no-cache'); header('X-Robots-Tag: noindex, nofollow'); header('Referrer-Policy: no-referrer');
  header('Content-Disposition: ' . ($baixar ? 'attachment' : 'inline') . '; filename="horarios-da-equipe.ics"'); header('Content-Length: ' . strlen($o)); echo $o; exit;
}

/** Pedidos do app e da página da equipe. */
function eq_atende(array $B): void {
  $d = db(); $a = (string)($B['a'] ?? '');
  $um = function (string $sql, array $p) use ($d) { $s = $d->prepare($sql); $s->execute($p); return um($s); };
  $conta = function (string $id) use ($d): int { $s = $d->prepare('SELECT COUNT(*) FROM equipe_celulares WHERE envio=?'); $s->execute([$id]); return (int)umc($s); };

  if (in_array($a, ['publicar', 'situacao', 'cancelar'], true)) { // produtor, com a conta dele
    $u = usuario(); limite('equipe' . $u['id'], 300, 600);
    $pode = !EQ_SO_ADMIN || eh_admin($u); if ($a === 'publicar' && !$pode) erro('Os avisos ainda não estão liberados para esta conta.', 403);
    $cid = (string)($B['id'] ?? ''); if (!preg_match('/^[A-Za-z0-9_.-]{1,40}$/', $cid)) erro('Cronograma inválido.');
    $f = $um('SELECT * FROM equipe_envios WHERE user_id=? AND cron_id=? AND cancelado=0 ORDER BY criado DESC', [$u['id'], $cid]);
    if ($a === 'situacao') sai(['data' => ['pode' => $pode, 'envio' => $f && eq_vale($f) ? ['t' => $f['token'], 'celulares' => $conta($f['id'])] : null]]);
    if ($a === 'cancelar') {
      if ($f) {
        $d->beginTransaction();
        $d->prepare('UPDATE equipe_envios SET cancelado=1, eventos=\'[]\', hoteis=\'[]\', atualizado=? WHERE id=?')->execute([agora(), $f['id']]);
        $d->prepare('DELETE FROM equipe_disparos WHERE envio=?')->execute([$f['id']]);
        $d->prepare('DELETE FROM equipe_celulares WHERE envio=?')->execute([$f['id']]);
        $d->commit();
        require_once __DIR__ . '/whatsapp.php'; if (wa_chaves()) { wa_instalar(); wa_para_envio($f['id']); }
      }
      sai(['data' => true]);
    }
    // publicar: mesma regra de quem baixa o PDF (teste ou plano valendo)
    $p = $um('SELECT teste_ate,plano_ate FROM perfis WHERE id=?', [$u['id']]);
    if (!eh_admin($u) && (!$p || max((string)$p['teste_ate'], (string)$p['plano_ate']) <= agora())) erro('Os avisos para a equipe fazem parte do plano Pro.', 402);
    $ev = eq_eventos($B['eventos'] ?? null); $fim = end($ev)['t'];
    if ($fim < time()) erro('Todos os horários deste cronograma já passaram.');
    $min = (int)($B['antes'] ?? 120); if (!in_array($min, [30, 60, 120, 180, 360, 720, 1440], true)) $min = 120;
    $tit = mb_substr(trim((string)($B['titulo'] ?? '')) ?: 'Cronograma', 0, 140); $exp = gmdate('Y-m-d H:i:s', $fim + 2 * 86400);
    $js = json_encode($ev, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); $hot = json_encode(eq_hoteis($B['hoteis'] ?? null), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); $mud = [];
    $d->beginTransaction();
    if ($f && $f['expira'] >= agora()) {
      $id = $f['id']; $tok = $f['token']; $mud = eq_mudancas(json_decode($f['eventos'], true) ?: [], $ev);
      $d->prepare('UPDATE equipe_envios SET titulo=?,antes=?,eventos=?,hoteis=?,rev=rev+1,expira=?,atualizado=? WHERE id=?')->execute([$tit, $min * 60, $js, $hot, $exp, agora(), $id]);
    } else {
      if ($f) $d->prepare('UPDATE equipe_envios SET cancelado=1 WHERE id=?')->execute([$f['id']]);
      $id = uuid(); $tok = b64u(random_bytes(18));
      $d->prepare('INSERT INTO equipe_envios (id,user_id,cron_id,token,titulo,antes,eventos,hoteis,expira,criado,atualizado) VALUES (?,?,?,?,?,?,?,?,?,?,?)')->execute([$id, $u['id'], $cid, $tok, $tit, $min * 60, $js, $hot, $exp, agora(), agora()]);
    }
    eq_fila($id, $ev, $min * 60);
    if ($mud) {
      $t = implode("\n", array_slice($mud, 0, 3)) . (count($mud) > 3 ? "\nE mais " . (count($mud) - 3) . '. Toque para ver tudo.' : '');
      $d->prepare('INSERT INTO equipe_disparos (envio,tipo,quando,evento,texto) VALUES (?,?,?,?,?)')->execute([$id, 'mudou', time(), $fim, $t]);
    }
    $d->commit();
    sai(['data' => ['t' => $tok, 'celulares' => $conta($id), 'mudancas' => count($mud)]]);
  }

  // equipe: entra só com o link, sem conta
  limite('equipelink' . ip(), 300, 600);
  $tok = (string)($B['t'] ?? ''); $f = eq_pelo_link($tok);
  if ($a === 'desligar') {
    $s = $B['celular'] ?? []; $end = is_array($s) ? (string)($s['endpoint'] ?? '') : '';
    if ($f) $d->prepare('DELETE FROM equipe_celulares WHERE id=?')->execute([hash('sha256', $f['id'] . $end)]);
    sai(['data' => true]);
  }
  if (!$f) sai(['data' => ['fim' => true]]);
  if ($a === 'ler') require_once __DIR__ . '/whatsapp.php';
  if ($a === 'ler') sai(['data' => (($zap = wa_botao($f)) ? ['zap' => $zap] : []) + ['titulo' => $f['titulo'], 'antes' => (int)$f['antes'], 'eventos' => json_decode($f['eventos'], true) ?: [], 'hoteis' => json_decode($f['hoteis'], true) ?: [], 'atualizado' => iso($f['atualizado']), 'chave' => eq_publica(), 'agora' => time()]]);
  if ($a === 'ligar') {
    limite('equipeligar' . ip(), 80, 3600);
    $s = $B['celular'] ?? []; $k = is_array($s) && is_array($s['keys'] ?? null) ? $s['keys'] : []; $end = is_array($s) ? (string)($s['endpoint'] ?? '') : '';
    $p = (string)($k['p256dh'] ?? ''); $au = (string)($k['auth'] ?? '');
    if (!eq_endereco_ok($end) || strlen(b64u_dec($p)) !== 65 || strlen(b64u_dec($au)) !== 16) erro('Este navegador não aceita avisos. Tente pelo Chrome ou pelo Safari.');
    $id = hash('sha256', $f['id'] . $end); $ja = $um('SELECT id FROM equipe_celulares WHERE id=?', [$id]);
    if (!$ja && $conta($f['id']) >= EQ_MAX_CELULARES) erro('Este cronograma já chegou ao limite de celulares.');
    $d->prepare('DELETE FROM equipe_celulares WHERE id=?')->execute([$id]);
    $d->prepare('INSERT INTO equipe_celulares (id,envio,endereco,p256dh,auth,criado) VALUES (?,?,?,?,?,?)')->execute([$id, $f['id'], $end, $p, $au, agora()]);
    $entregue = null;
    if (!$ja) { // primeiro aviso na hora: a pessoa vê que funcionou
      $prox = null; foreach (json_decode($f['eventos'], true) ?: [] as $e) if ($e['t'] > time()) { $prox = $e; break; }
      $entregue = eq_manda([['id' => $id, 'endereco' => $end, 'p256dh' => $p, 'auth' => $au]], ['titulo' => 'Avisos ligados', 'texto' => $prox ? 'Próximo horário: ' . $prox['d'] . ' ' . eq_lugar($prox) . ' · ' . $prox['x'] : $f['titulo'], 't' => $tok, 'tag' => 'ligado'], 300) > 0;
    }
    sai(['data' => ['ok' => true, 'entregue' => $entregue]]);
  }
  erro('Ação desconhecida.', 404);
}

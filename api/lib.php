<?php
// Pé na Estrada: servidor próprio (PHP + MySQL). Sem senhas aqui: tudo vem do pne-config.php.
declare(strict_types=1);
date_default_timezone_set('UTC');
function cfg(): array {
  static $c = null;
  if ($c !== null) return $c;
  $p = getenv('PNE_CONFIG') ?: dirname(__DIR__, 2) . '/pne-config.php';
  if (!is_file($p)) $p = __DIR__ . '/config.php';
  $c = is_file($p) ? (array)require $p : [];
  return $c;
}
function db(): PDO {
  static $d = null;
  if ($d) return $d;
  $c = cfg();
  if (!empty($c['DB_DSN'])) { $d = new PDO($c['DB_DSN'], $c['DB_USER'] ?? null, $c['DB_SENHA'] ?? null); if (strpos($c['DB_DSN'], 'sqlite:') === 0) { $d->exec('PRAGMA busy_timeout=15000'); try { if (strtolower((string)umc($d->query('PRAGMA journal_mode'))) !== 'wal') $d->exec('PRAGMA journal_mode=WAL'); } catch (Throwable $e) {} } }
  elseif (!empty($c['DB_NOME'])) { $d = new PDO('mysql:host=' . ($c['DB_HOST'] ?? 'localhost') . ';dbname=' . $c['DB_NOME'] . ';charset=utf8mb4', $c['DB_USER'] ?? '', $c['DB_SENHA'] ?? ''); }
  else {
    // Sem configuração: banco SQLite em arquivo, fora de public_html (sem senha para configurar).
    $dir = dirname(__DIR__, 2); $f = $dir . '/pne-dados.sqlite';
    if (!is_dir($dir) || !is_writable($dir)) { $dir = __DIR__ . '/dados'; if (!is_dir($dir)) @mkdir($dir, 0750); $f = $dir . '/pne-dados.sqlite'; @file_put_contents($dir . '/.htaccess', "Require all denied\n"); }
    $d = new PDO('sqlite:' . $f, null, null, [PDO::ATTR_TIMEOUT => 15]); $d->exec('PRAGMA busy_timeout=15000'); try { if (strtolower((string)umc($d->query('PRAGMA journal_mode'))) !== 'wal') $d->exec('PRAGMA journal_mode=WAL'); } catch (Throwable $e) {} $d->exec('PRAGMA synchronous=NORMAL');
  }
  $d->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
  $d->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
  if ($d->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') $d->exec("SET time_zone='+00:00'");
  instalar_tabelas($d);
  instalar_indicacoes($d);
  garantir_admins($d);
  return $d;
}
function garantir_admins(PDO $d): void {
  $lista = array_filter(array_map('strtolower', array_map('trim', explode(',', (string)(cfg()['ADMIN_EMAIL'] ?? 'adrielribeiro983@gmail.com,contato@penaestrada.online')))));
  $q = $d->prepare($d->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? 'INSERT OR IGNORE INTO admins (email) VALUES (?)' : 'INSERT IGNORE INTO admins (email) VALUES (?)');
  $t = $d->prepare('SELECT 1 FROM admins WHERE email=?');
  foreach ($lista as $e) { $t->execute([$e]); if (!umc($t)) $q->execute([$e]); }
}
function instalar_tabelas(PDO $d): void {
  try { $d->query('SELECT 1 FROM ficha_hist LIMIT 1'); return; } catch (Throwable $e) {}
  $sqlite = $d->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
  $sql = file_get_contents(__DIR__ . '/schema.sql'); if ($sqlite) $sql = str_replace('AUTO_INCREMENT', 'AUTOINCREMENT', $sql);
  foreach (explode(';', $sql) as $q) { $q = trim($q); if ($q === '') continue; try { $d->exec($q); } catch (Throwable $e) { if (!preg_match('/already exists|Duplicate key name/i', $e->getMessage())) throw $e; } }
}
function instalar_indicacoes(PDO $d): void {
  try { $d->query('SELECT 1 FROM indicacoes LIMIT 1'); return; } catch (Throwable $e) {}
  $sqlite = $d->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
  $ai = $sqlite ? 'AUTOINCREMENT' : 'AUTO_INCREMENT';
  $q = [
    'CREATE TABLE IF NOT EXISTS afiliados (user_id CHAR(36) NOT NULL PRIMARY KEY, codigo VARCHAR(12) NOT NULL UNIQUE, criado DATETIME NOT NULL)',
    'CREATE TABLE IF NOT EXISTS afil_config (chave VARCHAR(40) NOT NULL PRIMARY KEY, valor VARCHAR(200) NOT NULL)',
    'CREATE TABLE IF NOT EXISTS indicacoes (id INTEGER PRIMARY KEY ' . $ai . ', indicador CHAR(36) NOT NULL, indicado CHAR(36) NOT NULL UNIQUE, codigo VARCHAR(12) NOT NULL, criado DATETIME NOT NULL, status VARCHAR(10) NOT NULL DEFAULT \'pendente\', valor_cents INT, taxa INT, comissao_cents INT, confirmado_em DATETIME, pago_em DATETIME)',
    'CREATE INDEX indicacoes_indicador ON indicacoes (indicador, status)',
  ];
  foreach ($q as $x) { try { $d->exec($x); } catch (Throwable $e) { if (!preg_match('/already exists|Duplicate key name/i', $e->getMessage())) throw $e; } }
}
function afil_taxa(): int {
  $s = db()->prepare("SELECT valor FROM afil_config WHERE chave='taxa'"); $s->execute(); $v = umc($s);
  return $v === false || $v === null ? 20 : max(1, min(50, (int)$v));
}

function um(PDOStatement $s) { $r = $s->fetch(); $s->closeCursor(); return $r; }
function umc(PDOStatement $s) { $r = $s->fetchColumn(); $s->closeCursor(); return $r; }
function agora(): string { return gmdate('Y-m-d H:i:s'); }
function mais(string $iv): string { return gmdate('Y-m-d H:i:s', strtotime($iv)); }
function iso(?string $s): ?string { return $s ? str_replace(' ', 'T', $s) . 'Z' : null; }
function uuid(): string { $b = random_bytes(16); $b[6] = chr(ord($b[6]) & 0x0f | 0x40); $b[8] = chr(ord($b[8]) & 0x3f | 0x80); $h = bin2hex($b); return substr($h,0,8).'-'.substr($h,8,4).'-'.substr($h,12,4).'-'.substr($h,16,4).'-'.substr($h,20); }
function sai($d, int $code = 200): void { http_response_code($code); header('Content-Type: application/json; charset=utf-8'); echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }
function erro(string $m, int $code = 400): void { sai(['error' => ['message' => $m]], $code); }
function ip(): string { return substr((string)($_SERVER['REMOTE_ADDR'] ?? '0'), 0, 45); }
function limite(string $chave, int $max, int $segundos): void {
  $d = db(); $k = substr(hash('sha256', $chave), 0, 40);
  $r = $d->prepare('SELECT n, ate FROM limites WHERE chave=?'); $r->execute([$k]); $x = um($r);
  if ($x && $x['ate'] > agora()) {
    if ((int)$x['n'] >= $max) erro('Too many requests. Rate limit: tente de novo em alguns minutos.', 429);
    $d->prepare('UPDATE limites SET n=n+1 WHERE chave=?')->execute([$k]);
  } else {
    $d->prepare('DELETE FROM limites WHERE chave=?')->execute([$k]);
    $d->prepare('INSERT INTO limites (chave,n,ate) VALUES (?,1,?)')->execute([$k, mais("+$segundos seconds")]);
  }
}
function enviar_email(string $para, string $assunto, string $texto, ?string $link = null, string $botao = 'Abrir'): bool {
  $c = cfg(); $de = $c['EMAIL_DE'] ?? 'contato@penaestrada.online';
  $esc = fn($t) => nl2br(htmlspecialchars($t, ENT_QUOTES, 'UTF-8'));
  // texto simples: o link vai sozinho numa linha, para virar clicável em qualquer leitor
  $plano = $texto . ($link ? "\n\n" . $link . "\n" : '');
  $html = '<div style="font-family:Arial,Helvetica,sans-serif;font-size:16px;color:#222;max-width:520px">' . $esc($texto);
  if ($link) $html .= '<p style="margin:24px 0"><a href="' . htmlspecialchars($link, ENT_QUOTES, 'UTF-8') . '" style="background:#f59e0b;color:#111;text-decoration:none;font-weight:bold;padding:14px 22px;border-radius:10px;display:inline-block">' . htmlspecialchars($botao, ENT_QUOTES, 'UTF-8') . '</a></p><p style="font-size:13px;color:#666">Se o botão não abrir, copie e cole este endereço no navegador:<br><a href="' . htmlspecialchars($link, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($link, ENT_QUOTES, 'UTF-8') . '</a></p>';
  $html .= '</div>';
  if (!empty($c['MAIL_LOG'])) { file_put_contents($c['MAIL_LOG'], "TO:$para\nSUBJ:$assunto\n$texto\n\n$link\n----\n", FILE_APPEND); return true; }
  $b = 'pne' . bin2hex(random_bytes(8));
  $h = "From: Pé na Estrada <$de>\r\nReply-To: $de\r\nMIME-Version: 1.0\r\nContent-Type: multipart/alternative; boundary=\"$b\"";
  $corpo = "--$b\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($plano)) . "--$b\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html)) . "--$b--";
  return @mail($para, '=?UTF-8?B?' . base64_encode($assunto) . '?=', $corpo, $h, '-f' . $de);
}
function site(): string { return rtrim((string)(cfg()['SITE_URL'] ?? 'https://penaestrada.online'), '/'); }
function mesma_origem(?string $u, string $padrao): string {
  $s = site();
  if ($u && strpos($u, $s . '/') === 0 && !preg_match('/[\r\n]/', $u)) return explode('#', $u)[0];
  return $s . '/' . $padrao;
}
function usuario(bool $exigir = true): ?array {
  $a = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
  if (!$a && function_exists('getallheaders')) { foreach (getallheaders() as $k => $v) if (strtolower($k) === 'authorization') $a = $v; }
  if (!$a) $a = (string)($_SERVER['HTTP_X_PNE_TOKEN'] ?? '');
  $t = preg_replace('/^Bearer\s+/i', '', trim((string)$a));
  if (strlen($t) < 40) { if ($exigir) erro('JWT: sessão ausente. Entre de novo.', 401); return null; }
  $s = db()->prepare('SELECT u.id,u.email FROM sessoes s JOIN usuarios u ON u.id=s.user_id WHERE s.hash=? AND s.expira>?');
  $s->execute([hash('sha256', $t), agora()]); $u = um($s);
  if (!$u) { if ($exigir) erro('JWT expired. Entre de novo.', 401); return null; }
  return $u;
}
function eh_admin(array $u): bool {
  $s = db()->prepare('SELECT 1 FROM admins WHERE LOWER(email)=LOWER(?)'); $s->execute([$u['email']]); return (bool)umc($s);
}
function nova_sessao(string $uid): array {
  $t = bin2hex(random_bytes(32)); $exp = mais('+60 days');
  db()->prepare('INSERT INTO sessoes (hash,user_id,criado,expira) VALUES (?,?,?,?)')->execute([hash('sha256', $t), $uid, agora(), $exp]);
  db()->prepare('DELETE FROM sessoes WHERE expira<?')->execute([agora()]);
  $e = db()->prepare('SELECT email FROM usuarios WHERE id=?'); $e->execute([$uid]);
  return ['access_token' => $t, 'token_type' => 'bearer', 'expires_at' => strtotime($exp), 'user' => ['id' => $uid, 'email' => umc($e)]];
}
function novo_token(string $uid, string $tipo, string $dur): string {
  $t = bin2hex(random_bytes(24));
  db()->prepare('DELETE FROM tokens WHERE user_id=? AND tipo=?')->execute([$uid, $tipo]);
  db()->prepare('INSERT INTO tokens (hash,user_id,tipo,expira) VALUES (?,?,?,?)')->execute([hash('sha256', $t), $uid, $tipo, mais($dur)]);
  return $t;
}
function usa_token(string $t, string $tipo): ?string {
  $s = db()->prepare('SELECT user_id FROM tokens WHERE hash=? AND tipo=? AND expira>?'); $s->execute([hash('sha256', $t), $tipo, agora()]);
  $u = umc($s); if (!$u) return null;
  db()->prepare('DELETE FROM tokens WHERE hash=?')->execute([hash('sha256', $t)]); return (string)$u;
}
function email_ok(string $e): bool { return strlen($e) <= 190 && (bool)filter_var($e, FILTER_VALIDATE_EMAIL); }

function objs($v) { // {} vazio não pode virar [] na volta para o navegador
  if (is_array($v)) { if (!$v) return new stdClass(); if (array_keys($v) !== range(0, count($v) - 1)) foreach ($v as $k => $x) if ($x === []) $v[$k] = new stdClass(); }
  return $v;
}

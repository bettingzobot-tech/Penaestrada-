<?php
/* Cópia de segurança do banco SQLite. Só roda pela linha de comando (cron da Hostinger), nunca pelo navegador.
   Cron sugerido (1x por dia): php /home/SEU_USUARIO/domains/penaestrada.online/public_html/api/backup.php */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require __DIR__ . '/lib.php';
$c = cfg();
if (!empty($c['DB_DSN']) && strpos($c['DB_DSN'], 'sqlite:') === 0) { $f = substr($c['DB_DSN'], 7); }
elseif (!empty($c['DB_HOST'])) { fwrite(STDERR, "Banco MySQL: use a copia de seguranca do hPanel (Bancos de dados).\n"); exit(2); }
else {
  $dir = dirname(__DIR__, 2); $f = $dir . '/pne-dados.sqlite';
  if (!is_file($f)) $f = __DIR__ . '/dados/pne-dados.sqlite';
}
if (!is_file($f)) { fwrite(STDERR, "Banco nao encontrado.\n"); exit(1); }
$pasta = dirname($f) . '/pne-backups'; if (!is_dir($pasta)) @mkdir($pasta, 0750, true);
@file_put_contents($pasta . '/.htaccess', "Require all denied\n");
$dest = $pasta . '/pne-' . date('Y-m-d-His') . '-' . bin2hex(random_bytes(2)) . '.sqlite';
$d = new PDO('sqlite:' . $f); $d->exec('PRAGMA busy_timeout=15000');
$d->exec("VACUUM INTO " . $d->quote($dest)); @chmod($dest, 0640);
$ok = new PDO('sqlite:' . $dest);
$chk = $ok->query('PRAGMA integrity_check')->fetchColumn();
if ($chk !== 'ok') { @unlink($dest); fwrite(STDERR, "Copia com erro de integridade, descartada.\n"); exit(1); }
$todos = glob($pasta . '/pne-*.sqlite'); sort($todos);
while (count($todos) > 14) @unlink(array_shift($todos));
echo "Copia criada: " . basename($dest) . " (" . filesize($dest) . " bytes). Guardadas: " . count($todos) . "\n";

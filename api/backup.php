<?php
/* Cópia de segurança do banco SQLite. Só roda pela linha de comando, nunca pelo navegador.
   O site já faz uma cópia por dia sozinho. Este arquivo serve para fazer uma cópia na hora ou pelo cron:
   php /home/SEU_USUARIO/domains/penaestrada.online/public_html/api/backup.php */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require __DIR__ . '/lib.php';
$f = arquivo_sqlite();
if ($f === null) { fwrite(STDERR, "Banco MySQL: use a copia de seguranca do hPanel (Bancos de dados).\n"); exit(2); }
if (!is_file($f)) { fwrite(STDERR, "Banco nao encontrado.\n"); exit(1); }
try { $dest = copia_seguranca($f); } catch (Throwable $e) { fwrite(STDERR, $e->getMessage() . "\n"); exit(1); }
@touch(dirname($dest) . '/.ultima');
echo 'Copia criada: ' . basename($dest) . ' (' . filesize($dest) . " bytes)\n";

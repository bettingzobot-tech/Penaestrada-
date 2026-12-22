<?php
// Roda UMA vez para criar as tabelas: https://penaestrada.online/api/instalar.php?k=SUA_FRASE
// (a frase é a INSTALAR_CHAVE do pne-config.php). Depois apague este arquivo.
require __DIR__ . '/lib.php';
header('Content-Type: text/plain; charset=utf-8');
$c = cfg();
if (empty($c['INSTALAR_CHAVE']) || !hash_equals((string)$c['INSTALAR_CHAVE'], (string)($_GET['k'] ?? ''))) { http_response_code(403); exit("Chave incorreta ou pne-config.php não encontrado.\n"); }
try { $d = db(); } catch (Throwable $e) { http_response_code(500); exit("Não consegui conectar ao banco. Confira os dados no pne-config.php.\n"); }
$sqlite = $d->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
$sql = file_get_contents(__DIR__ . '/schema.sql');
if ($sqlite) $sql = str_replace('AUTO_INCREMENT', 'AUTOINCREMENT', $sql);
$n = 0;
foreach (explode(';', $sql) as $q) {
  $q = trim($q); if ($q === '') continue;
  try { $d->exec($q); $n++; }
  catch (Throwable $e) { if (!preg_match('/already exists|Duplicate key name/i', $e->getMessage())) { http_response_code(500); exit("Erro: " . $e->getMessage() . "\n"); } }
}
if (!empty($c['ADMIN_EMAIL'])) {
  $s = $d->prepare($sqlite ? 'INSERT OR IGNORE INTO admins (email) VALUES (?)' : 'INSERT IGNORE INTO admins (email) VALUES (?)'); $s->execute([strtolower($c['ADMIN_EMAIL'])]);
}
echo "Pronto. Tabelas conferidas ($n comandos). Administrador: " . ($c['ADMIN_EMAIL'] ?? '-') . "\nAgora APAGUE o arquivo api/instalar.php.\n";

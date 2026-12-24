<?php
// As tabelas são criadas sozinhas no primeiro acesso. Este arquivo só confere.
// Só responde pela linha de comando ou com ?chave= igual a INSTALAR_CHAVE do pne-config.php.
require __DIR__ . '/lib.php';
$chave = (string)(cfg()['INSTALAR_CHAVE'] ?? '');
if (PHP_SAPI !== 'cli' && (strlen($chave) < 12 || !hash_equals($chave, (string)($_GET['chave'] ?? '')))) { http_response_code(404); exit; }
header('Content-Type: text/plain; charset=utf-8');
try { $d = db(); echo 'Pronto. Banco: ' . $d->getAttribute(PDO::ATTR_DRIVER_NAME) . ". Tabelas conferidas.\n"; } catch (Throwable $e) { http_response_code(500); echo "Falha ao abrir o banco.\n"; }

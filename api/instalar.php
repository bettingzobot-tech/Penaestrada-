<?php
// As tabelas são criadas sozinhas no primeiro acesso. Este arquivo só confere.
require __DIR__ . '/lib.php';
header('Content-Type: text/plain; charset=utf-8');
try { $d = db(); echo "Pronto. Banco: " . $d->getAttribute(PDO::ATTR_DRIVER_NAME) . ". Tabelas conferidas.\n"; } catch (Throwable $e) { http_response_code(500); echo "Falha ao abrir o banco.\n"; }

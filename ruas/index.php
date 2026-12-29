<?php
// Um quadrado do mapa de ruas (0,025 grau): /ruas/?q=linha_coluna. Dados do OpenStreetMap, ODbL (ver LICENCA.txt).
// Fica fora de api/ para o celular poder guardar a cópia. Não recebe nada do cronograma nem de quem abre.
if (!preg_match('/^(-?\d{1,5})_(-?\d{1,5})$/', (string)($_GET['q'] ?? ''), $m)) { http_response_code(400); exit; }
$f = @fopen(__DIR__ . '/q_' . (int)floor($m[1] / 40) . '_' . (int)floor($m[2] / 40) . '.dat', 'rb'); $z = '';
if ($f) {
  $n = unpack('N', (string)fread($f, 4))[1]; $i = json_decode((string)stream_get_contents($f, $n), true)["$m[1]_$m[2]"] ?? null;
  if ($i) { fseek($f, 4 + $n + $i[0]); $z = (string)stream_get_contents($f, $i[1]); }
}
header('Cache-Control: public, max-age=2592000');
header('Content-Type: application/octet-stream');
if ($z === '') { http_response_code(204); exit; }
ini_set('zlib.output_compression', '0');
if (strpos((string)($_SERVER['HTTP_ACCEPT_ENCODING'] ?? ''), 'gzip') === false) $z = (string)gzdecode($z);
else { header('Content-Encoding: gzip'); header('Vary: Accept-Encoding'); }
header('Content-Length: ' . strlen($z)); echo $z;

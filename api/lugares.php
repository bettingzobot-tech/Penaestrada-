<?php
// Lugares perto do hotel, para a página da equipe. A base fica na pasta lugares/ (Overture Maps, ver
// LICENCAS.txt), então nenhum dado do cronograma sai deste servidor. A regra principal: só lista
// lugares quando tem certeza de qual é o hotel; na dúvida, devolve as opções para a pessoa escolher.
if (!function_exists('db')) exit;

function lg_le(string $f) { $p = __DIR__ . '/lugares/' . $f . '.dat'; return is_file($p) ? json_decode((string)gzdecode((string)file_get_contents($p)), true) : null; }
function lg_norma(string $s): string {
  $s = strtr(mb_strtolower($s), ['á'=>'a','à'=>'a','â'=>'a','ã'=>'a','ä'=>'a','é'=>'e','ê'=>'e','è'=>'e','í'=>'i','ì'=>'i','ó'=>'o','ô'=>'o','õ'=>'o','ö'=>'o','ú'=>'u','ü'=>'u','ç'=>'c','ñ'=>'n','’'=>' ',"'"=>' ']);
  return trim((string)preg_replace('/[^a-z0-9]+/', ' ', $s));
}
/** Metros em linha reta. Coordenadas em graus x 100000. */
function lg_metros(int $a, int $o, int $b, int $p): float {
  return hypot(($a - $b) * 1.11195, ($o - $p) * 1.11195 * cos(deg2rad($a / 1e5)));
}
/** "Uberlândia - MG" => [UF, lat, lon, nome], ou null se a cidade não existe ou o nome serve a mais de uma. */
function lg_cidade(string $c): ?array {
  $n = lg_norma($c); $T = lg_le('cidades'); if ($n === '' || !$T) return null;
  $uf = '';
  if (preg_match('/^(.+) ([a-z]{2})$/', $n, $m) && isset($T[$m[1]])) foreach ($T[$m[1]] as $x) if (strtolower($x[0]) === $m[2]) return [$x[0], $x[1], $x[2], $m[1]];
  if (!isset($T[$n]) || count($T[$n]) !== 1) return null;
  $x = $T[$n][0]; return [$x[0], $x[1], $x[2], $n];
}
/** Palavras que identificam o hotel, sem as genéricas nem o nome da cidade. */
function lg_palavras(string $nome, string $cidade): array { // $cidade já vem com a UF
  $fora = array_merge(explode(' ', 'hotel hoteis hotels pousada hostel resort flat inn by de do da dos das e o a the em no na'), explode(' ', $cidade));
  $t = array_values(array_unique(array_filter(explode(' ', lg_norma($nome)), fn($p) => $p !== '')));
  $r = array_values(array_diff($t, $fora));
  return $r ?: array_values(array_diff($t, ['hotel', 'pousada', 'de', 'do', 'da', 'e']));
}
function lg_igual(string $a, string $b): bool {
  return $a === $b || (strlen($a) >= 5 && strlen($b) >= 5 && !preg_match('/\d/', $a . $b) && levenshtein($a, $b) <= 1);
}
function lg_parecido(array $a, array $b): float {
  if (!$a || !$b) return 0; $n = 0;
  foreach ($a as $x) foreach ($b as $y) if (lg_igual($x, $y)) { $n++; break; }
  return 2 * $n / (count($a) + count($b));
}
/** [rua sem o tipo, número] */
function lg_rua(string $e): array {
  $p = preg_split('/,| - /u', $e); $r = lg_norma($p[0] ?? '');
  $r = (string)preg_replace('/^(rua|r|avenida|av|alameda|al|praca|pc|pca|travessa|tv|rodovia|rod|estrada|est) /', '', $r); $num = '';
  if (preg_match('/^(.*\D) (\d{1,5})$/', $r, $m) && count($p) < 2) { $r = $m[1]; $num = $m[2]; }
  for ($i = 1; $num === '' && $i < min(3, count($p)); $i++) if (preg_match('/^\s*(?:n[ºo°.]*\s*)?(\d{1,5})\b/iu', $p[$i], $m)) $num = $m[1];
  return [$r, $num];
}
/** true: mesmo endereço; false: endereço diferente; null: não dá para saber. */
function lg_mesmo_endereco(string $a, string $b): ?bool {
  [$ra, $na] = lg_rua($a); [$rb, $nb] = lg_rua($b);
  if (strlen($ra) < 2 || strlen($rb) < 2) return null;
  $pa = array_values(array_filter(explode(' ', $ra), fn($x) => strlen($x) > 2 || ctype_digit($x))); $pb = array_values(array_filter(explode(' ', $rb), fn($x) => strlen($x) > 2 || ctype_digit($x)));
  if (!$pa || !$pb) return null;
  if ($ra !== $rb && lg_parecido($pa, $pb) < 0.66) return false;
  return $na === '' || $nb === '' || abs((int)$na - (int)$nb) <= 30;
}
/** ['ok', hotel] | ['escolher', hotéis] | ['nao'] */
function lg_hotel(array $h): array {
  $c = lg_cidade($h['cidade']); if (!$c) return ['nao'];
  $la = (int)round($c[1] * 1e5); $lo = (int)round($c[2] * 1e5); $fora = $c[3] . ' ' . strtolower($c[0]); $q = lg_palavras($h['hotel'], $fora); if (!$q) return ['nao'];
  $L = [];
  for ($a = (int)floor($c[1] - .32); $a <= (int)floor($c[1] + .32); $a++) for ($o = (int)floor($c[2] - .34); $o <= (int)floor($c[2] + .34); $o++) foreach (lg_le("h_{$a}_{$o}") ?? [] as $x) {
    $d = lg_metros($la, $lo, $x[2], $x[3]); $daqui = lg_norma($x[4]) === $c[3];
    if ($d > ($daqui ? 60000 : 35000)) continue;
    $p = lg_parecido($q, $w = lg_palavras($x[0], $fora)); if ($p < .3) continue;
    $todas = !array_filter($q, fn($a) => !array_filter($w, fn($b) => lg_igual($a, $b))); // o nome procurado inteiro está neste
    if (!$todas && $p < .75) continue;
    $e = trim($h['endereco']) === '' ? null : lg_mesmo_endereco($h['endereco'], $x[1]);
    $L[] = ['nome' => $x[0], 'rua' => $x[1], 'cid' => $x[4], 'la' => $x[2], 'lo' => $x[3], 'p' => $p + ($e === true ? 1 : 0) - ($daqui ? 0 : .1), 'e' => $e, 'x' => $p];
  }
  usort($L, fn($a, $b) => $b['p'] <=> $a['p']);
  // o mesmo hotel costuma aparecer mais de uma vez na base
  $U = []; foreach ($L as $x) { foreach ($U as $y) if (lg_metros($x['la'], $x['lo'], $y['la'], $y['lo']) < 250 && lg_parecido(lg_palavras($x['nome'], $fora), lg_palavras($y['nome'], $fora)) >= .5) continue 2; $U[] = $x; }
  if (!$U) return ['nao'];
  $t = $U[0];
  $certo = $t['e'] === true && !(isset($U[1]) && $U[1]['e'] === true && $U[1]['p'] >= $t['p'] - .1);
  // sem endereço para conferir, o nome tem de ser igual e nenhum outro hotel da região pode ser parecido
  if (!$certo && $t['e'] === null) $certo = $t['x'] > .99 && $t['p'] > .95 && !isset($U[1]);
  if ($certo) return ['ok', $t];
  return ['escolher', array_slice($U, 0, 8)];
}
/** Lugares por tipo, do mais perto para o mais longe: [tipo => [[nome, categoria, rua, telefone, metros, metros a leste, metros a norte]...]] */
function lg_perto(int $la, int $lo): array {
  // tipo => [raio, raio se vierem poucos, quantos]
  $R = ['c' => [1500, 4000, 15], 'm' => [2000, 5000, 6], 'f' => [2000, 5000, 6], 's' => [8000, 8000, 5], 'h' => [10000, 10000, 4], 'l' => [3000, 5000, 4], 'i' => [6000, 6000, 4]];
  $S = array_fill_keys(array_keys($R), []); $g = $la / 1e5; $k = $lo / 1e5;
  $poe = function (array $x) use (&$S, $R, $la, $lo) { $d = lg_metros($la, $lo, $x[5], $x[6]); if (isset($R[$x[0]]) && $d <= $R[$x[0]][1]) $S[$x[0]][] = [$x[1], $x[2], $x[3], $x[4], (int)round($d), (int)round(($x[6] - $lo) * 1.11195 * cos(deg2rad($la / 1e5))), (int)round(($x[5] - $la) * 1.11195)]; };
  foreach (lg_casas($g, $k, .1) as [$a, $o]) foreach (lg_le("r_{$a}_{$o}") ?? [] as $x) $poe($x);
  foreach (lg_casas($g, $k, .05) as [$a, $o]) {
    $f = @fopen(__DIR__ . "/lugares/p_{$a}_{$o}.dat", 'rb'); if (!$f) continue;
    $n = unpack('N', (string)fread($f, 4))[1]; $I = json_decode((string)stream_get_contents($f, $n), true) ?: [];
    for ($y = (int)floor($g * 20) - 1; $y <= (int)floor($g * 20) + 1; $y++) for ($x = (int)floor($k * 20) - 1; $x <= (int)floor($k * 20) + 1; $x++) if (isset($I["{$y}_{$x}"])) {
      [$p, $t] = $I["{$y}_{$x}"]; fseek($f, 4 + $n + $p); foreach (json_decode((string)gzdecode((string)stream_get_contents($f, $t)), true) ?: [] as $z) $poe($z);
    }
    fclose($f);
  }
  foreach ($S as $t => &$l) { usort($l, fn($a, $b) => $a[4] <=> $b[4]); $p = array_values(array_filter($l, fn($x) => $x[4] <= $R[$t][0])); $l = array_slice(count($p) >= 4 ? $p : $l, 0, $R[$t][2]); }
  return array_filter($S);
}
/** Quadrados de 1 grau que tocam a volta do ponto. */
function lg_casas(float $g, float $k, float $m): array {
  $r = []; for ($a = (int)floor($g - $m); $a <= (int)floor($g + $m); $a++) for ($o = (int)floor($k - $m); $o <= (int)floor($k + $m); $o++) $r[] = [$a, $o]; return $r;
}
/** Pedido da página da equipe: {t: link, i: posição do hotel, e: hotel escolhido pela pessoa ("lat,lon")}. */
function lg_atende(array $B): void {
  limite('lugares' . ip(), 240, 3600);
  $f = eq_pelo_link((string)($B['t'] ?? '')); if (!$f) erro('Este link não vale mais.', 404);
  $h = (json_decode((string)$f['hoteis'], true) ?: [])[(int)($B['i'] ?? -1)] ?? null; if (!$h) erro('Hotel não encontrado.', 404);
  $r = lg_hotel($h); $e = (string)($B['e'] ?? '');
  if ($r[0] === 'escolher' && $e !== '') foreach ($r[1] as $x) if ($x['la'] . ',' . $x['lo'] === $e) { $r = ['ok', $x]; break; }
  $lim = fn($x) => ['id' => $x['la'] . ',' . $x['lo'], 'nome' => $x['nome'], 'rua' => $x['rua'], 'cid' => $x['cid']];
  if ($r[0] === 'ok') sai(['data' => ['s' => 'ok', 'hotel' => $lim($r[1]), 'grupos' => (object)lg_perto($r[1]['la'], $r[1]['lo'])]]);
  sai(['data' => ['s' => $r[0], 'opcoes' => array_map($lim, $r[1] ?? [])]]);
}

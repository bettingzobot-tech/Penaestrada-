<?php
// Cronogramas guardados na conta. Cada pessoa só enxerga os seus, com ou sem plano ativo.
if (!function_exists('db')) exit;
const CRON_MAX_ITENS = 400;
const CRON_MAX_TOTAL = 60000000; // bytes por conta
$u = usuario(); $pdo = db(); $uid = $u['id'];
limite('cron' . $uid, 900, 600);
$a = (string)($B['a'] ?? ''); $id = (string)($B['id'] ?? '');

if ($a === 'lista') {
  $s = $pdo->prepare('SELECT id,rev,apagado FROM cronogramas WHERE user_id=?'); $s->execute([$uid]);
  sai(['data' => array_map(fn($r) => ['id' => (string)$r['id'], 'rev' => (int)$r['rev'], 'apagado' => (bool)$r['apagado']], $s->fetchAll())]);
}
if (!preg_match('/^[A-Za-z0-9_.-]{1,40}$/', $id)) erro('Cronograma inválido.');
$s = $pdo->prepare('SELECT rev,apagado,dados,tam FROM cronogramas WHERE user_id=? AND id=?'); $s->execute([$uid, $id]); $atual = um($s);

if ($a === 'ler') {
  if (!$atual) sai(['data' => null]);
  sai(['data' => ['id' => $id, 'rev' => (int)$atual['rev'], 'apagado' => (bool)$atual['apagado'], 'dados' => $atual['apagado'] ? null : $atual['dados']]]);
}
$rev = (int)($B['rev'] ?? 0); // revisão que o aparelho conhecia
$conflito = function () use ($pdo, $uid, $id) {
  $s = $pdo->prepare('SELECT rev,apagado FROM cronogramas WHERE user_id=? AND id=?'); $s->execute([$uid, $id]); $r = um($s) ?: ['rev' => 0, 'apagado' => 0];
  sai(['data' => ['conflito' => true, 'rev' => (int)$r['rev'], 'apagado' => (bool)$r['apagado']]]);
};
if ($a === 'gravar') {
  $dados = (string)($B['dados'] ?? ''); $j = json_decode($dados);
  if (!is_object($j) || !is_array($j->shows ?? null) || (string)($j->id ?? '') !== $id) erro('Cronograma inválido.');
  // o aparelho ficou sem espaço e tirou a foto da cópia local: a da conta continua valendo
  if (!empty($B['semfoto']) && $atual && !$atual['apagado']) { $velho = json_decode($atual['dados']); if (!empty($velho->foto)) { $j->foto = $velho->foto; $dados = json_encode($j, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION); } }
  $tam = strlen($dados);
  if ($tam > 4400000) erro('Cronograma grande demais. Use uma foto menor.', 413);
  $s = $pdo->prepare('SELECT COUNT(*) AS n, COALESCE(SUM(tam),0) AS t FROM cronogramas WHERE user_id=? AND id<>? AND apagado=0'); $s->execute([$uid, $id]); $uso = um($s);
  if ((int)$uso['n'] >= CRON_MAX_ITENS || (int)$uso['t'] + $tam > CRON_MAX_TOTAL) erro('Espaço da conta cheio. Exclua cronogramas antigos.', 413);
  if (!$atual) {
    if ($rev !== 0) $conflito();
    try { $pdo->prepare('INSERT INTO cronogramas (user_id,id,dados,tam,rev,apagado,atualizado) VALUES (?,?,?,?,1,0,?)')->execute([$uid, $id, $dados, $tam, agora()]); }
    catch (PDOException $e) { $conflito(); }
    sai(['data' => ['rev' => 1]]);
  }
  $q = $pdo->prepare('UPDATE cronogramas SET dados=?,tam=?,rev=rev+1,apagado=0,atualizado=? WHERE user_id=? AND id=? AND rev=?');
  $q->execute([$dados, $tam, agora(), $uid, $id, $rev]);
  if (!$q->rowCount()) $conflito();
  sai(['data' => ['rev' => $rev + 1]]);
}
if ($a === 'apagar') {
  $q = $pdo->prepare("UPDATE cronogramas SET dados='',tam=0,rev=rev+1,apagado=1,atualizado=? WHERE user_id=? AND id=? AND rev=?");
  $q->execute([agora(), $uid, $id, $rev]);
  if (!$q->rowCount()) $conflito();
  // o aviso de "apagado" serve para os outros aparelhos; depois de um ano some de vez
  $pdo->prepare('DELETE FROM cronogramas WHERE user_id=? AND apagado=1 AND atualizado<?')->execute([$uid, mais('-1 year')]);
  sai(['data' => ['rev' => $rev + 1]]);
}
erro('Ação desconhecida.', 404);

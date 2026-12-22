<?php
// Consultas das tabelas (substitui o .from(...) do app). Cada tabela tem sua regra de acesso.
if (!function_exists('db')) exit;
$u = usuario(); $adm = eh_admin($u); $pdo = db();
$t = (string)($B['t'] ?? ''); $a = (string)($B['a'] ?? 'select');
$TIPOS = [
 'perfis' => ['id'=>'s','email'=>'s','tipo'=>'s','documento'=>'s','razao_social'=>'s','nome'=>'s','whatsapp'=>'s','cep'=>'s','rua'=>'s','numero'=>'s','complemento'=>'s','bairro'=>'s','cidade'=>'s','uf'=>'s','artista'=>'s','funcao'=>'s','aceite_em'=>'ts','aceita_novidades'=>'b','criado_em'=>'ts','teste_ate'=>'ts','plano_ate'=>'ts'],
 'avisos' => ['id'=>'i','titulo'=>'s','texto'=>'s','tipo'=>'s','criado_em'=>'ts','ate'=>'ts','ativo'=>'b'],
 'fichas' => ['id'=>'s','owner'=>'s','titulo'=>'s','data'=>'s','cidade'=>'s','contratante'=>'s','whatsapp'=>'s','token'=>'s','token_hash'=>'s','pin_hash'=>'s','status'=>'s','resp'=>'j','pend'=>'j','coment'=>'j','fin'=>'j','versao'=>'i','expira'=>'ts','revogada'=>'b','tentativas'=>'i','bloqueio_ate'=>'ts','contratante_visto'=>'ts','criado'=>'ts','atualizado'=>'ts','prazo'=>'s'],
 'ficha_hist' => ['id'=>'i','ficha'=>'s','quando'=>'ts','quem'=>'s','bloco'=>'s','resumo'=>'j'],
];
if (!isset($TIPOS[$t])) erro('Tabela desconhecida.', 404);
$tp = $TIPOS[$t];
// colunas que o navegador pode escrever
$ESCREVE = [
 'avisos' => ['titulo','texto','tipo','ate','ativo'],
 'fichas' => ['titulo','data','cidade','contratante','whatsapp','token','token_hash','pin_hash','status','resp','pend','coment','fin','expira','revogada','tentativas','bloqueio_ate','prazo','atualizado'],
];
$conv_in = function ($col, $v) use ($tp) {
  if ($v === null) return null;
  switch ($tp[$col]) {
    case 'ts': $x = strtotime((string)$v); return $x ? gmdate('Y-m-d H:i:s', $x) : null;
    case 'j': return json_encode($v, JSON_UNESCAPED_UNICODE);
    case 'b': return $v ? 1 : 0;
    case 'i': return (int)$v;
    default: return is_scalar($v) ? (string)$v : null;
  }
};
$conv_out = function (array $r) use ($tp) {
  foreach ($r as $k => $v) {
    if (!isset($tp[$k]) || $v === null) continue;
    switch ($tp[$k]) {
      case 'ts': $r[$k] = iso($v); break;
      case 'j': $r[$k] = objs(json_decode((string)$v, true)); if ($r[$k] === null) $r[$k] = new stdClass(); break;
      case 'b': $r[$k] = (bool)$v; break;
      case 'i': $r[$k] = (int)$v; break;
    }
  }
  return $r;
};
// filtros (.eq)
$onde = []; $par = [];
foreach ((array)($B['eq'] ?? []) as $c => $v) {
  if (!isset($tp[$c])) erro('Coluna inválida.'); $onde[] = "$c = ?"; $par[] = $conv_in($c, $v);
}
// regra de acesso por tabela
if ($t === 'perfis') { if ($a !== 'select') erro('Sem permissão.', 403); if (!$adm) { $onde[] = 'id = ?'; $par[] = $u['id']; } }
if ($t === 'avisos') {
  if ($a === 'select' && !$adm) { $onde[] = 'ativo = 1'; $onde[] = '(ate IS NULL OR ate > ?)'; $par[] = agora(); }
  if ($a !== 'select' && !$adm) erro('Sem permissão.', 403);
  if ($a === 'delete') erro('Sem permissão.', 403);
}
if ($t === 'fichas') { $onde[] = 'owner = ?'; $par[] = $u['id']; }
if ($t === 'ficha_hist') { $onde[] = 'ficha IN (SELECT id FROM fichas WHERE owner = ?)'; $par[] = $u['id']; if ($a !== 'select') erro('Sem permissão.', 403); }
$W = $onde ? ' WHERE ' . implode(' AND ', $onde) : '';
$limpa_escrita = function (array $row) use ($t, $tp, $ESCREVE, $conv_in) {
  $o = [];
  foreach ($row as $c => $v) {
    if (!isset($tp[$c])) erro('Coluna inválida.');
    if (!in_array($c, $ESCREVE[$t] ?? [], true)) { if ($t === 'fichas' && in_array($c, ['id','owner','criado','versao','contratante_visto'], true)) continue; erro('Coluna não permitida: ' . $c, 403); }
    $o[$c] = $conv_in($c, $v);
  }
  return $o;
};
$limite = max(1, min(1000, (int)($B['limit'] ?? 1000)));
$ordem = '';
if (!empty($B['order']) && isset($tp[$B['order'][0] ?? ''])) $ordem = ' ORDER BY ' . $B['order'][0] . (empty($B['order'][1]) ? ' DESC' : ' ASC');
$unico = !empty($B['single']);
$devolve = function (array $linhas) use ($conv_out, $unico, $B) {
  $linhas = array_map($conv_out, $linhas);
  if ($unico) { if (count($linhas) !== 1) { if (($B['single'] ?? '') === 'maybe' && count($linhas) === 0) sai(['data' => null]); erro('JSON object requested, multiple (or no) rows returned', 406); } sai(['data' => $linhas[0]]); }
  sai(['data' => $linhas]);
};
if ($a === 'select') {
  $s = $pdo->prepare("SELECT * FROM $t$W$ordem LIMIT $limite"); $s->execute($par); $devolve($s->fetchAll());
}
if ($a === 'insert') {
  $rows = $B['row'] ?? []; if (isset($rows[0]) === false) $rows = [$rows]; if (count($rows) > 20) erro('Muitas linhas.');
  $ids = [];
  foreach ($rows as $row) {
    $o = $limpa_escrita((array)$row);
    if ($t === 'avisos') { $o['criado_em'] = agora(); $o['titulo'] = mb_substr((string)($o['titulo'] ?? ''), 0, 120); $o['texto'] = mb_substr((string)($o['texto'] ?? ''), 0, 1000); if ($o['titulo'] === '' || $o['texto'] === '') erro('Preencha título e texto.'); if (!in_array($o['tipo'] ?? 'aviso', ['aviso','promo'], true)) erro('Tipo inválido.'); $o['tipo'] = $o['tipo'] ?? 'aviso'; }
    if ($t === 'fichas') {
      $id = uuid(); $o += ['id' => $id, 'owner' => $u['id'], 'criado' => agora(), 'atualizado' => agora()];
      foreach (['resp','pend','coment','fin'] as $j) if (!isset($o[$j])) $o[$j] = '{}';
      if (empty($o['token']) || strlen($o['token']) < 20 || empty($o['token_hash']) || strlen($o['token_hash']) !== 64) erro('Token inválido.');
      if (!isset($o['expira'])) $o['expira'] = mais('+90 days');
      if (isset($o['status']) && !in_array($o['status'], ['rascunho','enviado','preenchendo','revisao','confirmado','alterado'], true)) erro('Status inválido.');
    }
    $cols = array_keys($o);
    $pdo->prepare('INSERT INTO ' . $t . ' (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')')->execute(array_values($o));
    $ids[] = $t === 'fichas' ? $o['id'] : (int)$pdo->lastInsertId();
  }
  $s = $pdo->prepare("SELECT * FROM $t WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')'); $s->execute($ids);
  $devolve($s->fetchAll());
}
if ($a === 'update') {
  if (!$onde || ($t === 'fichas' && count($onde) < 2) ) erro('Filtro obrigatório.');
  $o = $limpa_escrita((array)($B['row'] ?? []));
  if ($t === 'fichas' && isset($o['status']) && !in_array($o['status'], ['rascunho','enviado','preenchendo','revisao','confirmado','alterado'], true)) erro('Status inválido.');
  if (!$o) sai(['data' => []]);
  $set = implode(',', array_map(fn($c) => "$c = ?", array_keys($o)));
  $pdo->prepare("UPDATE $t SET $set$W")->execute(array_merge(array_values($o), $par));
  sai(['data' => []]);
}
if ($a === 'delete') {
  if ($t !== 'fichas' || count($onde) < 2) erro('Sem permissão.', 403);
  $ids = $pdo->prepare("SELECT id FROM fichas$W"); $ids->execute($par);
  foreach ($ids->fetchAll(PDO::FETCH_COLUMN) as $id) { $pdo->prepare('DELETE FROM ficha_hist WHERE ficha=?')->execute([$id]); $pdo->prepare('DELETE FROM fichas WHERE id=? AND owner=?')->execute([$id, $u['id']]); }
  sai(['data' => []]);
}
erro('Ação desconhecida.');

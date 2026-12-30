<?php
// Contatos do produtor (nome, função e telefone) e o PDF que eles abrem por um link.
// Cada produtor só enxerga os seus contatos e os seus arquivos.
if (!function_exists('db')) exit;
require_once __DIR__ . '/whatsapp.php';

const CT_MAX = 500;            // contatos por conta
const CT_PDF_MAX = 9000000;    // bytes de um PDF
const CT_PDF_TOTAL = 150000000; // bytes de PDF por conta

function ct_instalar(): void {
  $d = db();
  try { $d->query('SELECT 1 FROM folhas LIMIT 1'); return; } catch (Throwable $e) {}
  foreach ([
    'CREATE TABLE IF NOT EXISTS contatos (id CHAR(36) NOT NULL PRIMARY KEY, user_id CHAR(36) NOT NULL, nome VARCHAR(80) NOT NULL, funcao VARCHAR(60) NOT NULL, fone VARCHAR(16) NOT NULL, criado DATETIME NOT NULL, atualizado DATETIME NOT NULL)',
    'CREATE UNIQUE INDEX contatos_dono ON contatos (user_id, fone)',
    'CREATE TABLE IF NOT EXISTS folhas (id CHAR(36) NOT NULL PRIMARY KEY, user_id CHAR(36) NOT NULL, cron_id VARCHAR(40) NOT NULL, publico VARCHAR(20) NOT NULL, token VARCHAR(40) NOT NULL UNIQUE, nome VARCHAR(140) NOT NULL, tam INT NOT NULL, expira DATETIME NOT NULL, atualizado DATETIME NOT NULL)',
    'CREATE UNIQUE INDEX folhas_dono ON folhas (user_id, cron_id, publico)',
  ] as $q) { try { $d->exec($q); } catch (Throwable $e) { if (!preg_match('/already exists|Duplicate key name/i', $e->getMessage())) throw $e; } }
}

/** Telefone com o código do país, só números. Sem código, vale o Brasil. Nulo se não parecer telefone. */
function ct_fone(string $v): ?string {
  $v = trim($v); $n = preg_replace('/\D/', '', $v) ?? '';
  if ($v !== '' && $v[0] === '+') return preg_match('/^(?!55)[1-9]\d{7,14}$|^55[1-9]\d{9,10}$/', $n) ? $n : null;
  $n = ltrim($n, '0');
  // celular tem 9 dígitos e começa com 9; fixo tem 8 e começa de 2 a 5
  if (preg_match('/^[1-9][1-9](9\d{8}|[2-5]\d{7})$/', $n)) return '55' . $n;
  return preg_match('/^55[1-9][1-9](9\d{8}|[2-5]\d{7})$/', $n) ? $n : null;
}

/** Pasta dos PDFs, fora do site: só saem pelo link. */
function ct_pasta(): string {
  $f = arquivo_sqlite(); $p = ($f ? dirname($f) : dirname(__DIR__, 2)) . '/pne-folhas';
  if (!is_dir($p)) @mkdir($p, 0750, true);
  if (!is_file($p . '/.htaccess')) @file_put_contents($p . '/.htaccess', "Require all denied\n");
  return $p;
}
function ct_arquivo(string $id): string { return ct_pasta() . '/' . $id . '.pdf'; }

/** Apaga arquivos e registros de uma lista de folhas. */
function ct_apaga_folhas(array $ids): void {
  foreach ($ids as $id) { db()->prepare('DELETE FROM folhas WHERE id=?')->execute([$id]); @unlink(ct_arquivo($id)); }
}
/** Limpeza diária: links vencidos e cronogramas apagados. */
function ct_limpa(): void {
  $s = db()->prepare('SELECT f.id FROM folhas f LEFT JOIN cronogramas c ON c.user_id=f.user_id AND c.id=f.cron_id WHERE f.expira<? OR c.apagado=1');
  $s->execute([agora()]); ct_apaga_folhas($s->fetchAll(PDO::FETCH_COLUMN));
}

function ct_atende(array $B): void {
  $d = db(); $u = usuario(); limite('contatos' . $u['id'], 600, 600); $a = (string)($B['a'] ?? '');
  $um = function (string $sql, array $p) use ($d) { $s = $d->prepare($sql); $s->execute($p); return um($s); };
  $lista = function () use ($d, $u): array {
    $s = $d->prepare('SELECT id,nome,funcao,fone FROM contatos WHERE user_id=?'); $s->execute([$u['id']]); return $s->fetchAll();
  };
  $tx = fn($k, $n) => mb_substr(trim(preg_replace('/\s+/u', ' ', is_string($B[$k] ?? null) ? $B[$k] : '') ?? ''), 0, $n);

  if ($a === 'lista') sai(['data' => $lista()] + (wa_on($u['id']) ? ['zap' => true] : []));
  if ($a === 'gravar') {
    $nome = $tx('nome', 80); $fone = ct_fone($tx('fone', 40)); $id = (string)($B['id'] ?? '');
    if ($nome === '') erro('Escreva o nome do contato.');
    if ($fone === null) erro('Confira o telefone. Use o DDD e, no celular, o 9 na frente, como (11) 98888-7777. Para outro país, comece com + e o código.');
    $igual = $um('SELECT id,nome FROM contatos WHERE user_id=? AND fone=?', [$u['id'], $fone]);
    if ($igual && $igual['id'] !== $id) erro('Este telefone já está na lista, como ' . $igual['nome'] . '.');
    if ($id !== '') {
      if (!$um('SELECT id FROM contatos WHERE user_id=? AND id=?', [$u['id'], $id])) erro('Este contato foi apagado em outro aparelho.', 404);
      $d->prepare('UPDATE contatos SET nome=?,funcao=?,fone=?,atualizado=? WHERE user_id=? AND id=?')->execute([$nome, $tx('funcao', 60), $fone, agora(), $u['id'], $id]);
    } else {
      if ((int)$um('SELECT COUNT(*) AS n FROM contatos WHERE user_id=?', [$u['id']])['n'] >= CT_MAX) erro('A lista chegou ao limite de ' . CT_MAX . ' contatos.');
      $id = uuid();
      $d->prepare('INSERT INTO contatos (id,user_id,nome,funcao,fone,criado,atualizado) VALUES (?,?,?,?,?,?,?)')->execute([$id, $u['id'], $nome, $tx('funcao', 60), $fone, agora(), agora()]);
    }
    sai(['data' => ['id' => $id, 'lista' => $lista()]]);
  }
  if ($a === 'apagar') {
    $d->prepare('DELETE FROM contatos WHERE user_id=? AND id=?')->execute([$u['id'], (string)($B['id'] ?? '')]);
    sai(['data' => ['lista' => $lista()]]);
  }

  $cid = (string)($B['cron'] ?? ''); $pub = (string)($B['publico'] ?? '');
  if (!preg_match('/^[A-Za-z0-9_.-]{1,40}$/', $cid) || !preg_match('/^[a-z]{0,20}$/', $pub)) erro('Cronograma inválido.');
  if ($a === 'tirar') { // o link do PDF deixa de abrir
    $s = $d->prepare('SELECT id FROM folhas WHERE user_id=? AND cron_id=?'); $s->execute([$u['id'], $cid]);
    ct_apaga_folhas($s->fetchAll(PDO::FETCH_COLUMN)); sai(['data' => true]);
  }
  if ($a === 'pdf') { // mesma regra de quem baixa o PDF: teste ou plano valendo
    $p = $um('SELECT teste_ate,plano_ate FROM perfis WHERE id=?', [$u['id']]);
    if (!eh_admin($u) && (!$p || max((string)$p['teste_ate'], (string)$p['plano_ate']) <= agora())) erro('Enviar o cronograma faz parte do plano Pro.', 402);
    limite('folha' . $u['id'], 60, 3600);
    $pdf = base64_decode((string)($B['pdf'] ?? ''), true); $tam = strlen((string)$pdf);
    if (!$pdf || strncmp($pdf, '%PDF-', 5) !== 0) erro('Não consegui gerar o PDF. Tente de novo.');
    if ($tam > CT_PDF_MAX) erro('O PDF ficou grande demais para o link. Use o botão Baixar PDF.', 413);
    $f = $um('SELECT id,token FROM folhas WHERE user_id=? AND cron_id=? AND publico=?', [$u['id'], $cid, $pub]);
    $uso = $um('SELECT COALESCE(SUM(tam),0) AS t FROM folhas WHERE user_id=? AND id<>?', [$u['id'], $f['id'] ?? '']);
    if ((int)$uso['t'] + $tam > CT_PDF_TOTAL) erro('Espaço dos PDFs cheio. Exclua cronogramas antigos.', 413);
    $fim = min(max((int)($B['fim'] ?? 0), time() + 23 * 86400), time() + 800 * 86400) + 7 * 86400;
    $id = $f['id'] ?? uuid(); $tok = $f['token'] ?? b64u(random_bytes(18)); $arq = ct_arquivo($id);
    if (@file_put_contents($arq . '.novo', $pdf, LOCK_EX) !== $tam || !@rename($arq . '.novo', $arq)) { @unlink($arq . '.novo'); error_log('pne folha: sem gravar'); erro('Não consegui guardar o PDF. Tente de novo em instantes.', 500); }
    $v = [$tx('nome', 140) ?: 'Cronograma', $tam, gmdate('Y-m-d H:i:s', $fim), agora()];
    if ($f) $d->prepare('UPDATE folhas SET nome=?,tam=?,expira=?,atualizado=? WHERE id=?')->execute([...$v, $id]);
    else $d->prepare('INSERT INTO folhas (nome,tam,expira,atualizado,id,user_id,cron_id,publico,token) VALUES (?,?,?,?,?,?,?,?,?)')->execute([...$v, $id, $u['id'], $cid, $pub, $tok]);
    if ($pub === 'todos' && wa_on($u['id'])) { wa_instalar(); wa_pdf_novo($u['id'], $cid); }
    sai(['data' => ['t' => $tok]]);
  }
  erro('Ação desconhecida.', 404);
}

/** Quem recebeu o link abre o PDF, sem conta. */
function ct_abre(string $t): void {
  limite('folhalink' . ip(), 300, 600); $f = null;
  if (preg_match('/^[A-Za-z0-9_-]{24}$/', $t)) {
    $s = db()->prepare('SELECT f.* FROM folhas f LEFT JOIN cronogramas c ON c.user_id=f.user_id AND c.id=f.cron_id WHERE f.token=? AND f.expira>=? AND COALESCE(c.apagado,0)=0');
    $s->execute([$t, agora()]); $f = um($s);
  }
  header('X-Robots-Tag: noindex, nofollow'); header('Cache-Control: no-store'); header('Referrer-Policy: no-referrer');
  $arq = $f ? ct_arquivo($f['id']) : '';
  if (!$f || !is_file($arq)) {
    http_response_code(404); header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="pt-BR"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Link vencido</title><body style="font:17px/1.5 system-ui;max-width:32em;margin:15vh auto;padding:0 20px"><h1 style="font-size:24px">Este link não vale mais</h1><p>O cronograma terminou ou o produtor cancelou o link. Peça o atual a quem enviou.</p>';
    exit;
  }
  $n = $f['nome'] . '.pdf'; $simples = preg_replace('/[^A-Za-z0-9 ._-]/', '', iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $n) ?: '') ?: 'Cronograma.pdf';
  header('Content-Type: application/pdf'); header('Content-Length: ' . filesize($arq));
  header('Content-Disposition: inline; filename="' . $simples . '"; filename*=UTF-8\'\'' . rawurlencode($n));
  readfile($arq); exit;
}

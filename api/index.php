<?php
// Pé na Estrada: API única. Tudo entra por aqui: index.php?op=...
require __DIR__ . '/lib.php';
header('X-Content-Type-Options: nosniff');
$op = (string)($_GET['op'] ?? '');
$B = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  // cronogramas levam foto e logo: só essa operação aceita pedidos maiores
  $max = ['cron' => 4500000, 'whatsapp' => 4500000, 'contatos' => 12500000][$op] ?? 900000;
  if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > $max) erro('Pedido grande demais.', 413);
  $raw = file_get_contents('php://input', false, null, 0, $max + 1);
  if (strlen($raw) > $max) erro('Pedido grande demais.', 413);
  $B = json_decode($raw, true); if (!is_array($B)) $B = [];
}
try { db(); copia_do_dia(); } catch (Throwable $e) { erro('Servidor indisponível. Tente de novo em instantes.', 503); }

try {
switch ($op) {
case 'pub': { sai(jwk_publica()); }
case 'signup': {
  $em = strtolower(trim((string)($B['email'] ?? ''))); $pw = (string)($B['password'] ?? ''); $d = (array)($B['data'] ?? []);
  if (!email_ok($em)) erro('Invalid e-mail.');
  if (strlen($pw) < 8 || strlen($pw) > 200) erro('A senha precisa ter pelo menos 8 caracteres.');
  limite('signup' . ip(), 8, 3600);
  $ts = cfg()['TURNSTILE_SECRET'] ?? '';
  if ($ts) {
    $ch = curl_init('https://challenges.cloudflare.com/turnstile/v0/siteverify');
    curl_setopt_array($ch, [CURLOPT_POST => 1, CURLOPT_RETURNTRANSFER => 1, CURLOPT_TIMEOUT => 8, CURLOPT_POSTFIELDS => http_build_query(['secret' => $ts, 'response' => (string)($B['captchaToken'] ?? ''), 'remoteip' => ip()])]);
    $j = json_decode((string)curl_exec($ch), true); curl_close($ch);
    if (empty($j['success'])) erro('Verificação de humano falhou. Recarregue a página e tente de novo.');
  }
  $pdo = db();
  $x = $pdo->prepare('SELECT 1 FROM usuarios WHERE email=?'); $x->execute([$em]);
  if (umc($x)) erro('User already registered', 422);
  $doc = preg_replace('/\D/', '', (string)($d['documento'] ?? '')); $doc = substr($doc, 0, 14);
  if ($doc !== '') { $x = $pdo->prepare('SELECT 1 FROM perfis WHERE documento=?'); $x->execute([$doc]); if (umc($x)) erro('Documento duplicado: este CPF ou CNPJ já tem uma conta.', 422); }
  $id = uuid(); $cut = fn($k, $n) => mb_substr(trim((string)($d[$k] ?? '')), 0, $n);
  $pdo->beginTransaction();
  $pdo->prepare('INSERT INTO usuarios (id,email,senha,confirmado,criado) VALUES (?,?,?,0,?)')->execute([$id, $em, password_hash($pw, PASSWORD_DEFAULT), agora()]);
  $pdo->prepare('INSERT INTO perfis (id,email,tipo,documento,razao_social,nome,whatsapp,cep,rua,numero,complemento,bairro,cidade,uf,artista,funcao,aceite_em,aceita_novidades,criado_em,teste_ate) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
    ->execute([$id, $em, $cut('tipo', 2), $doc ?: null, $cut('razao_social', 140), $cut('nome', 120), $cut('whatsapp', 20), $cut('cep', 8), $cut('rua', 140), $cut('numero', 12), $cut('complemento', 60), $cut('bairro', 80), $cut('cidade', 80), $cut('uf', 2), $cut('artista', 120), $cut('funcao', 60),
      !empty($d['aceite_em']) && strtotime((string)$d['aceite_em']) ? gmdate('Y-m-d H:i:s', strtotime((string)$d['aceite_em'])) : agora(), (($d['aceita_novidades'] ?? '') === 'true') ? 1 : 0, agora(), agora()]); // o teste só começa em confirmar_conta()
  $pdo->commit();
  // Indique e ganhe: grava quem indicou. Nunca derruba o cadastro.
  try {
    $rf = (string)($B['ref'] ?? ''); $rf = preg_match('/^[A-Za-z0-9]{4,12}$/', $rf) ? strtoupper($rf) : '';
    if (strlen($rf) >= 4 && strlen($rf) <= 12) {
      $q = $pdo->prepare('SELECT user_id FROM afiliados WHERE codigo=?'); $q->execute([$rf]); $ind = umc($q);
      if ($ind && $ind !== $id) {
        $wa = preg_replace('/\D/', '', (string)($d['whatsapp'] ?? ''));
        $q = $pdo->prepare('SELECT whatsapp FROM perfis WHERE id=?'); $q->execute([$ind]); $waInd = preg_replace('/\D/', '', (string)umc($q));
        if ($wa === '' || $wa !== $waInd) $pdo->prepare('INSERT INTO indicacoes (indicador,indicado,codigo,criado) VALUES (?,?,?,?)')->execute([$ind, $id, $rf, agora()]);
      }
    }
  } catch (Throwable $e) { error_log('pne indicacao: ' . $e->getMessage()); }
  $tk = novo_token($id, 'confirma', '+3 days');
  $volta = mesma_origem((string)($B['redirectTo'] ?? ''), 'entrar.html');
  $foi = enviar_email($em, 'Confirme seu e-mail · Pé na Estrada', "Olá!\n\nPara ativar sua conta e começar o teste grátis de 48 horas, toque no botão abaixo.\n\nSe não foi você, ignore esta mensagem.\n\nPé na Estrada", site() . '/api/index.php?op=confirmar&t=' . $tk . ($volta !== site() . '/entrar.html' ? '&r=' . rawurlencode($volta) : ''), 'Confirmar meu e-mail');
  if (!$foi) error_log('pne email: falha no envio (cadastro)');
  sai(['user' => ['id' => $id, 'email' => $em], 'envio' => $foi]);
}
case 'confirmar': {
  $u = usa_token((string)($_GET['t'] ?? ''), 'confirma');
  $volta = mesma_origem((string)($_GET['r'] ?? ''), 'entrar.html');
  if ($u) confirmar_conta($u);
  header('Location: ' . $volta . ($u ? '' : (strpos($volta, '#') === false ? '#error_description=link+invalido' : '')));
  exit;
}
case 'resend': {
  $em = strtolower(trim((string)($B['email'] ?? ''))); if (!email_ok($em)) erro('Invalid e-mail.');
  limite('resend' . $em, 4, 3600); limite('resendip' . ip(), 12, 3600);
  $s = db()->prepare('SELECT id FROM usuarios WHERE email=? AND confirmado=0'); $s->execute([$em]); $id = umc($s);
  if ($id) {
    $tk = novo_token((string)$id, 'confirma', '+3 days'); $volta = mesma_origem((string)($B['redirectTo'] ?? ''), 'entrar.html');
    $foi = enviar_email($em, 'Confirme seu e-mail · Pé na Estrada', "Olá!\n\nPara ativar sua conta, toque no botão abaixo.\n\nPé na Estrada", site() . '/api/index.php?op=confirmar&t=' . $tk . ($volta !== site() . '/entrar.html' ? '&r=' . rawurlencode($volta) : ''), 'Confirmar meu e-mail');
    if (!$foi) { error_log('pne email: falha no envio (reenvio)'); erro('Falha no envio do e-mail.', 502); }
  } else {
    // o cadastro já diz se o e-mail tem conta; aqui o aviso claro evita esperar um e-mail que não vem
    $s = db()->prepare('SELECT 1 FROM usuarios WHERE email=?'); $s->execute([$em]);
    erro(umc($s) ? 'Conta já confirmada.' : 'Conta não encontrada.', 404);
  }
  sai(['ok' => true]);
}
case 'signin': {
  $em = strtolower(trim((string)($B['email'] ?? ''))); $pw = (string)($B['password'] ?? '');
  // só senha errada conta: por aparelho e conta, por conta e por endereço de internet
  $lim = [['login' . ip() . '|' . $em, 10, 900], ['loginconta|' . $em, 50, 3600], ['loginip|' . ip(), 60, 900]];
  foreach ($lim as [$k, $max, $seg]) limite_confere($k, $max);
  $s = db()->prepare('SELECT id,senha,confirmado FROM usuarios WHERE email=?'); $s->execute([$em]); $u = um($s);
  // sem conta, confere uma senha qualquer para gastar o mesmo tempo
  $ok = password_verify($pw, $u ? $u['senha'] : '$2y$10$tso./VVUYdSHZYAVGE.UWePqLuL58PWWM1gevXh3JDtzi5Zmsrmze');
  if (!$u || !$ok) { foreach ($lim as [$k, , $seg]) limite_soma($k, $seg); erro('Invalid login credentials', 400); }
  if (!(int)$u['confirmado']) erro('Email not confirmed', 400);
  sai(['session' => nova_sessao($u['id'])]);
}
case 'signout': {
  $a = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ($_SERVER['HTTP_X_PNE_TOKEN'] ?? ''));
  $t = preg_replace('/^Bearer\s+/i', '', trim((string)$a));
  if (strlen($t) >= 40) db()->prepare('DELETE FROM sessoes WHERE hash=?')->execute([hash('sha256', $t)]);
  sai(['ok' => true]);
}
case 'me': { $u = usuario(); sai(['user' => ['id' => $u['id'], 'email' => $u['email']]]); }
case 'recover': {
  $em = strtolower(trim((string)($B['email'] ?? ''))); if (!email_ok($em)) erro('Invalid e-mail.');
  limite('rec' . $em, 4, 3600); limite('recip' . ip(), 12, 3600);
  $s = db()->prepare('SELECT id FROM usuarios WHERE email=?'); $s->execute([$em]); $id = umc($s);
  if ($id) {
    $tk = novo_token((string)$id, 'recupera', '+1 hour'); $volta = mesma_origem((string)($B['redirectTo'] ?? ''), 'entrar.html');
    $foi = enviar_email($em, 'Nova senha · Pé na Estrada', "Olá!\n\nPara criar uma nova senha, toque no botão abaixo. O link vale por 1 hora.\n\nSe não foi você, ignore esta mensagem.\n\nPé na Estrada", $volta . '#type=recovery&t=' . $tk, 'Criar nova senha');
    if (!$foi) { error_log('pne email: falha no envio (senha)'); erro('Falha no envio do e-mail.', 502); }
  } else erro('Conta não encontrada.', 404);
  sai(['ok' => true]);
}
case 'setpass': {
  $pw = (string)($B['password'] ?? ''); if (strlen($pw) < 8 || strlen($pw) > 200) erro('A senha precisa ter pelo menos 8 caracteres.');
  limite('setpass' . ip(), 20, 3600);
  if (!empty($B['recovery'])) {
    $uid = usa_token((string)$B['recovery'], 'recupera'); if (!$uid) erro('Link vencido ou já usado.', 400);
    db()->prepare('UPDATE usuarios SET senha=? WHERE id=?')->execute([password_hash($pw, PASSWORD_DEFAULT), $uid]);
    confirmar_conta($uid);
    db()->prepare('DELETE FROM sessoes WHERE user_id=?')->execute([$uid]);
    sai(['session' => nova_sessao($uid)]);
  }
  $u = usuario();
  db()->prepare('UPDATE usuarios SET senha=? WHERE id=?')->execute([password_hash($pw, PASSWORD_DEFAULT), $u['id']]);
  db()->prepare('DELETE FROM sessoes WHERE user_id=? AND hash<>?')->execute([$u['id'], $u['sessao']]);
  sai(['ok' => true]);
}
case 'excluir': { // apaga a conta e tudo o que é dela; pede a senha de novo
  $u = usuario(); $pdo = db();
  limite_confere('excluir' . $u['id'], 5);
  $s = $pdo->prepare('SELECT senha FROM usuarios WHERE id=?'); $s->execute([$u['id']]);
  if (!password_verify((string)($B['password'] ?? ''), (string)umc($s))) { limite_soma('excluir' . $u['id'], 900); erro('Senha incorreta.', 400); }
  if (eh_admin($u)) erro('A conta de administrador não pode ser excluída por aqui.', 403);
  $s = $pdo->prepare('SELECT documento FROM perfis WHERE id=?'); $s->execute([$u['id']]); $marcas = marcas_teste((string)$u['email'], (string)umc($s));
  require_once __DIR__ . '/alertas.php'; eq_instalar();
  require_once __DIR__ . '/whatsapp.php'; wa_instalar();
  $s = $pdo->prepare('SELECT id FROM folhas WHERE user_id=?'); $s->execute([$u['id']]); $folhas = $s->fetchAll(PDO::FETCH_COLUMN);
  $pdo->beginTransaction();
  try {
    foreach ($marcas as $m) { $pdo->prepare('DELETE FROM testes_usados WHERE marca=?')->execute([$m]); $pdo->prepare('INSERT INTO testes_usados (marca,criado) VALUES (?,?)')->execute([$m, agora()]); }
    $pdo->prepare('DELETE FROM ficha_hist WHERE ficha IN (SELECT id FROM fichas WHERE owner=?)')->execute([$u['id']]);
    // indicações com comissão confirmada ficam, sem nome nem e-mail, para a conta de comissões fechar
    $pdo->prepare("DELETE FROM indicacoes WHERE status IN ('pendente','recusada') AND (indicador=? OR indicado=?)")->execute([$u['id'], $u['id']]);
    foreach (['equipe_disparos', 'equipe_celulares'] as $tab) $pdo->prepare("DELETE FROM $tab WHERE envio IN (SELECT id FROM equipe_envios WHERE user_id=?)")->execute([$u['id']]);
    foreach (['wa_pessoas', 'wa_msgs'] as $tab) $pdo->prepare("DELETE FROM $tab WHERE envio IN (SELECT id FROM equipe_envios WHERE user_id=?)")->execute([$u['id']]);
    foreach (['contatos' => 'user_id', 'folhas' => 'user_id', 'equipe_envios' => 'user_id', 'fichas' => 'owner', 'cronogramas' => 'user_id', 'afiliados' => 'user_id', 'tokens' => 'user_id', 'sessoes' => 'user_id', 'perfis' => 'id', 'usuarios' => 'id'] as $tab => $col) $pdo->prepare("DELETE FROM $tab WHERE $col=?")->execute([$u['id']]);
    $pdo->commit();
  } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
  foreach ($folhas as $f) @unlink(ct_arquivo($f));
  sai(['ok' => true]);
}
case 'lugares': require __DIR__ . '/alertas.php'; require __DIR__ . '/lugares.php'; eq_instalar(); lg_atende($B); exit;
case 'contatos': require __DIR__ . '/contatos.php'; ct_instalar(); ct_atende($B); exit;
case 'whatsapp': require __DIR__ . '/whatsapp.php'; wa_webhook($raw ?? ''); exit;
case 'zap': require __DIR__ . '/whatsapp.php'; wa_instalar(); wa_atende($B); exit;
case 'agenda': require __DIR__ . '/alertas.php'; eq_instalar(); eq_agenda((string)($_GET['t'] ?? ''), isset($_GET['baixar'])); exit;
case 'folha': require __DIR__ . '/contatos.php'; ct_instalar(); ct_abre((string)($_GET['t'] ?? '')); exit;
case 'cron': require __DIR__ . '/cronogramas.php'; exit;
case 'equipe-atalho': { // ícone da tela de início: abre o mesmo link
  $t = (string)($_GET['t'] ?? ''); if (!preg_match('/^[A-Za-z0-9_-]{24}$/', $t)) erro('Link inválido.', 404);
  header('Content-Type: application/manifest+json; charset=utf-8');
  echo json_encode(['id' => '/equipe.html?t=' . $t, 'name' => 'Horários da equipe', 'short_name' => 'Horários', 'start_url' => '/equipe.html?t=' . $t, 'scope' => '/equipe.html', 'display' => 'standalone', 'background_color' => '#0b0d12', 'theme_color' => '#0b0d12', 'lang' => 'pt-BR',
    'icons' => [['src' => '/icon-192.png', 'sizes' => '192x192', 'type' => 'image/png'], ['src' => '/icon-512.png', 'sizes' => '512x512', 'type' => 'image/png']]], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  exit;
}
case 'equipe': require __DIR__ . '/alertas.php'; eq_instalar(); eq_atende($B); exit;
case 'q': require __DIR__ . '/tabelas.php'; exit;
case 'rpc': require __DIR__ . '/rpc.php'; exit;
default: erro('Operação desconhecida.', 404);
}
} catch (PDOException $e) { error_log('pne: ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine()); erro('Erro no servidor. Tente de novo.', 500); }

<?php
/* Dispara os avisos da equipe que chegaram na hora. Só roda pela linha de comando, a cada minuto (cron):
   php /home/SEU_USUARIO/domains/penaestrada.online/public_html/api/disparo.php */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require __DIR__ . '/lib.php';
require __DIR__ . '/alertas.php';
require __DIR__ . '/whatsapp.php';
eq_instalar(); if (wa_chaves()) wa_instalar(); $d = db(); $ag = time();
$q = $d->prepare('SELECT * FROM equipe_disparos WHERE feito=0 AND quando<=? ORDER BY quando, id LIMIT 500'); $q->execute([$ag]);
foreach ($q->fetchAll() as $x) {
  // marca antes de mandar: duas execuções juntas não repetem o aviso
  $m = $d->prepare('UPDATE equipe_disparos SET feito=1 WHERE id=? AND feito=0'); $m->execute([$x['id']]);
  if (!$m->rowCount()) continue;
  $resta = (int)$x['evento'] - time();
  if ($resta < 30) continue; // o horário já passou: melhor não avisar do que avisar errado
  $s = $d->prepare('SELECT * FROM equipe_envios WHERE id=?'); $s->execute([$x['envio']]); $f = um($s);
  if (!$f || !eq_vale($f)) continue;
  try { wa_do_disparo($x, $f); } catch (Throwable $e) { error_log('pne whatsapp: ' . $e->getMessage()); } // nunca segura o aviso do navegador
  $s = $d->prepare('SELECT id,endereco,p256dh,auth FROM equipe_celulares WHERE envio=?'); $s->execute([$x['envio']]); $c = $s->fetchAll();
  if (!$c) continue;
  $tit = $x['tipo'] === 'mudou' ? 'Horário mudou · ' . $f['titulo'] : ($x['tipo'] === 'saida' ? 'Saída em ' . eq_falta($resta) : 'Em ' . eq_falta($resta));
  $n = eq_manda($c, ['titulo' => $tit, 'texto' => $x['texto'], 't' => $f['token'], 'tag' => $x['tipo'] . $x['id'], 'ate' => (int)$x['evento']], $x['tipo'] === 'mudou' ? min($resta, 86400) : $resta);
  echo $x['tipo'], ' ', $n, '/', count($c), "\n";
}
if (wa_on()) { $w = wa_despacha(); if ($w['ok'] || $w['falha']) echo 'whatsapp ', $w['ok'], ' ok, ', $w['falha'], " falha\n"; }
// uma vez por dia, tira o que venceu
if (gmdate('Hi', $ag) === '0610') {
  ct_instalar(); ct_limpa(); if (wa_chaves()) wa_limpa();
  $velho = mais('-30 days');
  foreach (['equipe_disparos', 'equipe_celulares'] as $t) $d->prepare("DELETE FROM $t WHERE envio IN (SELECT id FROM equipe_envios WHERE expira<? OR cancelado=1)")->execute([agora()]);
  $d->prepare('DELETE FROM equipe_envios WHERE expira<? OR (cancelado=1 AND atualizado<?)')->execute([$velho, $velho]);
}
// sinal de vida: aparece na saída da tarefa agendada, no painel da hospedagem
echo gmdate('H:i:s'), ' UTC ok', extension_loaded('curl') ? '' : ', falta curl', "\n";

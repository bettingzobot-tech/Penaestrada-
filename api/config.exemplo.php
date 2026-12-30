<?php
// Copie este conteúdo para o arquivo pne-config.php FORA da pasta public_html
// (em /domains/penaestrada.online/pne-config.php). Preencha com os dados do banco
// criado no hPanel. NÃO envie este arquivo preenchido para o GitHub nem para ninguém.
return [
  'DB_HOST' => 'localhost',
  'DB_NOME' => 'COLE_O_NOME_DO_BANCO',
  'DB_USER' => 'COLE_O_USUARIO_DO_BANCO',
  'DB_SENHA' => 'COLE_A_SENHA_DO_BANCO',
  'SITE_URL' => 'https://penaestrada.online',
  'EMAIL_DE' => 'contato@penaestrada.online',
  'SMTP_USUARIO' => '',       // caixa do domínio que envia os e-mails (assina com DKIM e evita o spam)
  'SMTP_SENHA' => '',
  'ADMIN_EMAIL' => 'adrielribeiro983@gmail.com',
  'INSTALAR_CHAVE' => 'INVENTE_UMA_FRASE_LONGA_SO_PARA_A_INSTALACAO',
  'TURNSTILE_SECRET' => '',   // opcional: Secret key do Cloudflare Turnstile
  // Avisos pelo WhatsApp, só com as mensagens grátis da API oficial da Meta. Sem estas chaves, fica desligado.
  'WA_LIGADO' => false,       // false: desligado. 'admin': só o administrador. true: todos
  'WA_NIVEL' => 'principais', // 'principais': PDF, próximas 24 horas, saídas e mudanças. 'todos': também 5 minutos antes
  'WA_FONE' => '',            // número que envia, com 55 e DDD, só números
  'WA_NUMERO_ID' => '',       // Phone number ID
  'WA_CHAVE' => '',           // token do usuário do sistema
  'WA_APP_SEGREDO' => '',     // App secret
  'WA_VERIFICA' => '',        // frase inventada, a mesma do campo Verify token
  'WA_TETO_MES' => 950,       // para aqui, antes das 1.000 grátis do mês. Acima de 980 não vale
];

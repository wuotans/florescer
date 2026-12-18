<?php
// Copie para config.php ou use variáveis de ambiente. Nunca versione o arquivo real.
// Prefira manter a configuração em diretório fora de public_html,
// apontando FLORESCER_CONFIG_FILE para ele.
return [
    'db_host' => 'localhost',
    'db_port' => '3306',
    'db_name' => 'USUARIO_florescer',
    'db_user' => 'USUARIO_florescer',
    'db_password' => '',
    // Gere 32 bytes aleatórios: php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'
    // Preserve a chave em backup seguro separado do banco de dados.
    'app_key' => '',
    // Cadastro público desativado: a clínica cria as contas das pacientes.
    'allow_registration' => false,
    'allow_insecure_localhost' => false,
];

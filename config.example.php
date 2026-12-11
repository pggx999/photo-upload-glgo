<?php
// Alternativa a SetEnv: copia este archivo como config.php (queda fuera de git y del DocumentRoot).
return [
    'FOTOS_KEY'       => '',                   // openssl rand -hex 16
    'FOTOS_ADMIN_KEY' => '',                   // otro token, para borrar (opcional)
    'FOTOS_TITLE'     => 'Fotos de la familia',
    // 'FOTOS_DATA'   => '/srv/fotos-data',  // por defecto ./data
    // 'FOTOS_MAX_MB' => '4096',
];

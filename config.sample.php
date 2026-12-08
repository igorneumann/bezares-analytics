<?php
/**
 * Copia este archivo como config.php y rellena los datos.
 * Las webs que se miden, los usuarios y el embudo se configuran desde el panel.
 */
return array(
    // Base de datos MySQL / MariaDB (crea una base de datos vacía en tu hosting). Las tablas se crean solas.
    'db_driver' => 'mysql',          // 'sqlite' solo para pruebas en local (usa storage/analytics.sqlite)
    'db_host'   => 'localhost',
    'db_name'   => 'bezares_analytics',
    'db_user'   => 'bezares_analytics',
    'db_pass'   => 'CAMBIA_ESTO',

    // Dirección pública (sin barra final): es la que sale en el código de seguimiento
    'base_url'  => 'https://analytics.bezares.com',

    // Clave que se pide una sola vez para crear el primer usuario (larga y aleatoria)
    'setup_key' => 'CAMBIA_ESTO_POR_UNA_CLAVE_LARGA',

    // Clave para los resúmenes diarios que reconocen al visitante sin cookies (64 caracteres aleatorios).
    // Si la dejas así, se genera una sola y se guarda en la base de datos.
    'secret'    => 'CAMBIA_ESTO_POR_UNA_CLAVE_LARGA',

    // Zona horaria de las cifras (días y horas)
    'timezone'  => 'Europe/Madrid',

    // Webs autorizadas además de las del panel (Configuración). Normalmente vacío.
    'allowed_origins' => array(),

    // Redirigir siempre a HTTPS (desactívalo solo para pruebas en local)
    'force_https' => true,

    // Si el servidor está detrás de un proxy/CDN (p. ej. Cloudflare), cabecera con la IP real del visitante,
    // por ejemplo 'HTTP_CF_CONNECTING_IP', y los rangos de esos proxies. Sin proxy, déjalo vacío.
    'client_ip_header' => '',
    'trusted_proxies'  => array(),

    // País del visitante sin enviar la IP a nadie: cabecera del proxy/CDN (solo desde trusted_proxies) o una base
    // GeoLite2-Country.mmdb (necesita la extensión maxminddb). Si no, se usa la zona horaria del navegador.
    'country_header' => 'HTTP_CF_IPCOUNTRY',
    'geoip_db'       => '',
);

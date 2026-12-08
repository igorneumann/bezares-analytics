# Bezares Analytics

Analítica web propia, sin cookies, para `analytics.bezares.com`. Es la pantalla **Analítica → Web** de Lumen convertida en una aplicación aparte, con usuario y contraseña y el mismo aspecto que el panel de [Bezares Chat](https://github.com/igorneumann/bezares-chat).

| Pieza | Dónde | Qué hace |
|---|---|---|
| Servidor PHP | este repositorio | Recibe las visitas (`/visitas`), las guarda en MySQL y las enseña en el panel |
| Código de seguimiento | `public/visitas.js` (unos 4 KB) | Lo carga la web: páginas vistas, tiempo a la vista, conversiones |
| Plugin de WordPress | [BZChat-plugin](https://github.com/igorneumann/BZChat-plugin) (1.2.0 o posterior) | El del chat: además del icono, añade el código de seguimiento, compatible con **Complianz** |

## Qué se ve

- **Ahora en la web** (se actualiza cada 30 s) y en qué páginas están.
- Visitas, visitantes únicos, rebote, tiempo medio y conversiones, comparados con el periodo anterior, y el gráfico por día.
- **Embudo** de hasta 5 páginas.
- Páginas más vistas (con exportación a CSV), de dónde llegan, campañas UTM.
- Dispositivo, navegador y sistema; **mapa del mundo** por países; horas y días con más visitas.
- **Robots**: los que se presentan como tales (Google, IA, SEO, redes) no cuentan nunca; los que dicen ser un navegador pero se comportan como un robot se apartan como sospechosos (se pueden incluir o ver solos).
- **Estado del código**: la última visita recibida y, si llegan visitas de una web sin autorizar, un botón para autorizarla.
- Conversiones: chats de Bezares Chat, formularios de Contact Form 7, WPForms, Gravity Forms, Elementor y Ninja Forms, y las propias con `bzaConversion('Nombre')`.

## Privacidad

- Sin cookies ni nada guardado en el navegador. Cada visitante se reconoce con un resumen (HMAC) de su IP, navegador y web con una clave que cambia cada día; el resumen se borra a los 2 días. Nunca se guarda la IP.
- No cuenta a quien tiene «No rastrear» o Global Privacy Control.
- Con **Complianz**, el plugin espera por defecto al consentimiento de **estadísticas** y deja de contar si se rechaza o se retira (`bzaStop()`).
- Visitas sueltas: 25 meses por defecto (se cambia en **Configuración**; 0 = siempre). Totales de cada día: siempre. La limpieza se hace sola.

## Requisitos

PHP 7.4+ (`pdo_mysql`, `json`, `mbstring`), MySQL 5.7+ / MariaDB 10.3+, Apache con `mod_rewrite` y HTTPS.

## Instalación

1. Crea el subdominio `analytics.bezares.com` con certificado SSL y apunta su carpeta raíz a **`public/`**. Si el hosting no lo permite, sube todo a la raíz: el `.htaccess` incluido redirige a `public/` y bloquea el resto.
2. Crea una base de datos MySQL vacía y un usuario con permisos sobre ella.
3. Copia `config.sample.php` como **`config.php`** y rellena la base de datos, `base_url`, una `setup_key` larga y un `secret` aleatorio.
4. Abre `https://analytics.bezares.com/`: se crean las tablas y te pide la `setup_key` para crear el **primer usuario**.
5. En **Configuración**, añade la web: `https://www.bezares.com`.
6. En WordPress, actualiza **Bezares Chat Widget** a la 1.2.1 y deja marcada «Contar las visitas en Bezares Analytics» (Ajustes → Bezares Chat). Para otra web, pega el código de **Instalar**.
7. En Complianz, añade un servicio de estadísticas «Bezares Analytics» (sin cookies) para que salga en la política de cookies.
8. En **Instalar → Comprobar la instalación**, elige la web (y si quieres una página) y pulsa **Comprobar**: abre la página como un visitante y dice si lleva el código (del plugin, esperando a Complianz o puesto a mano), qué versión del plugin, si manda las visitas a este servidor, si hay un plugin de caché que vaciar y cuándo llegó la última visita. Solo comprueba webs autorizadas, no sigue redirecciones a otras webs y, con `force_https`, no abre direcciones internas.

### Mostrar el panel dentro de otra web (iframe)

En **Configuración → Mostrar el panel en otras webs** se ponen las webs (con https://) que pueden enmarcar el panel, por ejemplo la intranet o Nextcloud → Sitios externos. Se aplica con `frame-ancestors` de la política de seguridad; sin ninguna, el panel no se puede enmarcar (`X-Frame-Options: DENY`). Dentro del marco hay que iniciar sesión igual. Las webs de `*.bezares.com` comparten la sesión normal; si alguna es de otro dominio, las cookies del panel pasan a `SameSite=None; Secure; Partitioned` para que el navegador las mande dentro del marco (esa sesión va aparte de la del panel abierto directamente).

Los usuarios se crean y se borran en **Usuarios**; cualquiera puede ponerle una contraseña nueva a otro. El acceso tiene límite de intentos (10 por IP y 20 por usuario cada 15 minutos) y «Recordar sesión 30 días».

## Pruebas en local

Con `'db_driver' => 'sqlite'` y `'force_https' => false` en `config.php` no hace falta MySQL:

```
php tools/demo.php                                   # 120 días de visitas de ejemplo (borra las que haya)
php -S localhost:8099 -t public public/index.php
```

## Archivos

- `app/bootstrap.php`: configuración, base de datos (MySQL o SQLite), tablas, límites y utilidades.
- `app/web.php`: recogida de visitas, cifras y la pantalla (portado de Lumen, `app/analytics/Web.php`).
- `app/ui.php`: periodo, cifras, barras, tablas y CSV. `public/charts.js`: los gráficos, sin librerías.
- `app/admin.php`: acceso, instalación, usuarios, configuración y la página «Instalar».
- `app/world-map.php` y `app/countries.php`: siluetas de Natural Earth 1:110m (dominio público) y nombres de los países.

# photo-upload-glgo

Galería familiar en un solo archivo PHP. Todos pueden **subir, ver y descargar fotos y videos** con un link privado, sin cuentas ni contraseñas.

- Link de acceso: `https://fotos.tudominio.cl/?k=TOKEN`. Sin el token la respuesta es 404.
- **Privado por defecto:** cada visitante queda identificado por una cookie y solo ve lo que subió él desde ese navegador. Todos pueden seguir subiendo.
- Link de administrador (`?k=TOKEN_ADMIN`, opcional): ve todo, puede borrar (de a uno desde el visor o varios con "Seleccionar") y tiene el botón **"Compartir con todos"**, que abre todas las fotos a todos los visitantes (y "Dejar privado" para volver atrás). Los cambios llegan solos a los navegadores abiertos.
- **Presentación para proyector** (solo admin): botón "▶ Presentación" a pantalla completa, con avance automático (3–30 s), fundido entre fotos, videos completos, orden cronológico o aleatorio, nombres y fecha opcionales y "zoom suave". Lo que se sube durante el evento entra a continuación. Teclas: espacio (pausa), ← → (anterior/siguiente), F (pantalla completa), Esc (salir). Los controles y el cursor se ocultan solos y la pantalla no se apaga mientras corre. Muestra todo, aunque no esté compartido.
- Pensado para celulares: sin zoom automático al escribir, sin scroll horizontal, y el botón "atrás" cierra el visor en vez de salir del sitio.
- HTML y JSON van comprimidos con gzip desde PHP (fotos, videos y ZIP ya vienen comprimidos).
- Subida por bloques con reintentos y reanudación, así que los videos grandes pasan por proxies y WAF sin subir límites.
- En PC se puede arrastrar y soltar fotos, videos o carpetas completas (con subcarpetas). Hay una sola cola de subida, 3 archivos en paralelo, y se pueden agregar más (soltando o con el botón) mientras sube; avisa antes de cerrar la pestaña si quedan pendientes.
- La galería se actualiza sola cada 10 s, la más nueva primero.
- Visor de fotos y reproductor de video con soporte de `Range`, lo que permite adelantar y es necesario para que el video funcione en iPhone.
- "Descargar todo" genera el ZIP al vuelo (sin archivo temporal, ZIP64 para más de 4 GB).
- Sin base de datos: los archivos van en `data/orig`, las miniaturas en `data/thumb` y el índice en `data/index.jsonl`.

Formatos aceptados: JPG, PNG, GIF, WebP, MP4, MOV, WebM, M4V y 3GP (se valida el contenido real con `finfo`).

## Estructura

| Archivo | Uso |
|---|---|
| `public/index.php` | La aplicación completa (DocumentRoot = `public/`) |
| `deploy/apache/fotos.conf` | Virtual host para Apache event + PHP-FPM, detrás de HAProxy |
| `deploy/php-fpm/fotos.conf` | Pool FPM dedicado (`ondemand`, límites de subida) |
| `public/.htaccess`, `.htaccess`, `data/.htaccess` | Mismas protecciones para cuando Apache usa `AllowOverride All` o el DocumentRoot apunta a la raíz del repo |
| `public/.user.ini` | Límites de PHP para PHP-FPM sin pool dedicado |
| `config.example.php` | Alternativa a `SetEnv` para la configuración |

## Requisitos

- Apache 2.4 con `proxy_fcgi` y `remoteip`, y PHP ≥ 8.0 (FPM) con `gd` y `fileinfo`
- Opcionales: `exif` (corrige la orientación de las miniaturas de celular) y `ffmpeg` (miniaturas de video en el servidor; si no está, el navegador genera la miniatura al subir)

## Instalación (Debian 12, PHP 8.2)

Si usas otra versión de PHP, cambia `8.2` en los comandos y en los dos archivos de `deploy/`.

```bash
# 1. Código y carpeta de datos
cd /var/www
git clone https://github.com/pggx999/photo-upload-glgo.git
chown www-data:www-data photo-upload-glgo/data
apt install php8.2-fpm php8.2-gd ffmpeg

# 2. Pool PHP-FPM dedicado
cp photo-upload-glgo/deploy/php-fpm/fotos.conf /etc/php/8.2/fpm/pool.d/fotos.conf

# 3. Virtual host con el token generado
cp photo-upload-glgo/deploy/apache/fotos.conf /etc/apache2/sites-available/fotos.conf
chmod 640 /etc/apache2/sites-available/fotos.conf
TOKEN=$(openssl rand -hex 16); ADMIN=$(openssl rand -hex 16)
sed -i -e "s/PEGA_AQUI_EL_TOKEN_ADMIN/$ADMIN/" -e "s/PEGA_AQUI_EL_TOKEN/$TOKEN/" /etc/apache2/sites-available/fotos.conf
nano /etc/apache2/sites-available/fotos.conf     # ServerName e IP del pfSense/WAF (RemoteIPInternalProxy)

# 4. Activar
a2enmod proxy_fcgi remoteip
a2ensite fotos
php-fpm8.2 -t && apachectl configtest && systemctl reload php8.2-fpm apache2
echo "Familia: https://fotos.tudominio.cl/?k=$TOKEN"
echo "Admin:   https://fotos.tudominio.cl/?k=$ADMIN"
```

En HAProxy, el backend apunta al puerto 80 del LXC con `option forwardfor`. TLS lo termina HAProxy; agrega también `http-request set-header X-Forwarded-Proto https` en el frontend HTTPS para que la cookie del visitante salga marcada como `Secure`.

## Qué incluye el vhost

- Solo `public/` queda expuesto; `data/` y `config.php` están fuera del DocumentRoot. Los archivos ocultos devuelven 403.
- Los tokens y el título se pasan con `SetEnv`, así que no quedan en el repo. Si `FOTOS_ADMIN_KEY` está vacío o es igual a `FOTOS_KEY`, el modo administrador queda desactivado.
- `SetEnv ap_trust_cgilike_cl 1`: desde Apache 2.4.59 (y en Debian 12 parchado por CVE-2024-24795), Apache descarta el `Content-Length` que envía PHP-FPM. Con esto se conserva, para que el navegador muestre tamaño y progreso al descargar videos y el ZIP.
- `RemoteIPHeader X-Forwarded-For` para registrar la IP real del cliente.
- Un log que no incluye la query string, para que el token no quede registrado.
- `LimitRequestBody` de 16 MB (los bloques de subida pesan ≤ 8 MB) y `ProxyTimeout 300`.

## Proxies

Cada petición de subida pesa como máximo un bloque (8 MB con el pool incluido) más unos KB. Si en algún momento pones Nginx delante, usa `client_max_body_size 16m` (el valor por defecto es 1 MB).

## Modo privado y compartido

- Al entrar, cada navegador recibe la cookie `fotos_uid` (aleatoria, `HttpOnly`, `SameSite=Lax`, se renueva en cada visita; los navegadores la mantienen hasta ~400 días). En el índice se guarda solo un hash de ella como dueño (`"o"`), y el dueño nunca se envía al navegador.
- En modo privado, la lista, las miniaturas, los originales y el ZIP de cada visitante incluyen solo lo suyo; pedir un archivo ajeno da 404.
- El estado del interruptor se guarda en `data/settings.json` (`{"shared": true|false}`).
- La cookie es por dispositivo y navegador: si alguien sube desde el celular y luego entra desde el PC, o borra las cookies, no verá lo anterior hasta que el admin comparta todo. Las fotos subidas antes de esta función no tienen dueño, así que solo el admin las ve hasta compartir.

## Administración

- **Borrar:** entra con el link de administrador. El borrado elimina el original y la miniatura, y agrega una línea `{"d": nombre}` a `data/index.jsonl`, que solo crece.
- **Cambiar el link de admin:** cambia `FOTOS_ADMIN_KEY` y recarga Apache.
- **Respaldo:** basta con la carpeta `data/`.
- **Cambiar el link:** cambia `FOTOS_KEY` en el vhost y recarga Apache. El link anterior deja de funcionar.
- **Actualizar:** `git -C /var/www/photo-upload-glgo pull`. Los datos no se tocan.
- Las subidas incompletas (`data/tmp/*.part`) se limpian solas después de 24 h.

## Notas

- El link es la credencial: con el familiar se sube y se ve lo propio (o todo, si está compartido); solo el de administrador ve todo, borra y comparte.
- Los videos HEVC de iPhone (`.mov`) se reproducen en Safari y en equipos con soporte HEVC. En otros navegadores puede que solo se puedan descargar.

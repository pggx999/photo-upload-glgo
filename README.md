# photo-upload-glgo

Galería familiar en un solo archivo PHP. Todos pueden **subir, ver y descargar fotos y videos** con un link privado, sin cuentas ni contraseñas.

- Link de acceso: `https://fotos.tudominio.cl/?k=TOKEN`. Sin el token la respuesta es 404.
- Subida por bloques con reintentos y reanudación, así que no hace falta subir `upload_max_filesize` y los videos grandes pasan por proxies y WAF.
- La galería se actualiza sola cada 10 s, la más nueva primero.
- Visor de fotos y reproductor de video con soporte de `Range`, lo que permite adelantar y es necesario para que el video funcione en iPhone.
- "Descargar todo" genera el ZIP al vuelo (sin archivo temporal, ZIP64 para más de 4 GB).
- Sin base de datos: los archivos van en `data/orig`, las miniaturas en `data/thumb` y el índice en `data/index.jsonl`.

Formatos aceptados: JPG, PNG, GIF, WebP, MP4, MOV, WebM, M4V y 3GP (se valida el contenido real con `finfo`).

## Requisitos

- Apache con PHP ≥ 8.0 y las extensiones `gd` y `fileinfo`
- Opcionales: `exif` (corrige la orientación de las miniaturas de celular) y `ffmpeg` (miniaturas de video en el servidor; si no está, el navegador genera la miniatura al subir)

```bash
apt install php8.3-gd ffmpeg        # ajusta la versión de PHP
```

## Instalación

```bash
cd /var/www
git clone https://github.com/pggx999/photo-upload-glgo.git
cd photo-upload-glgo
mkdir -p data && chown www-data:www-data data && chmod 750 data
openssl rand -hex 16                # -> token para FOTOS_KEY
```

El DocumentRoot es `public/`, así que `data/` y `config.php` quedan fuera del alcance web.

## Virtual host (Apache)

`/etc/apache2/sites-available/fotos.conf`:

```apache
<VirtualHost *:80>
    ServerName fotos.tudominio.cl
    DocumentRoot /var/www/photo-upload-glgo/public

    SetEnv FOTOS_KEY   "PEGA_AQUI_EL_TOKEN"
    SetEnv FOTOS_TITLE "Fotos de la familia"
    # SetEnv FOTOS_DATA   /srv/fotos-data      # otra ubicación para los datos
    # SetEnv FOTOS_MAX_MB 4096                 # máximo por archivo

    <Directory /var/www/photo-upload-glgo/public>
        Options -Indexes
        AllowOverride None
        Require all granted
        DirectoryIndex index.php
    </Directory>

    # Con PHP-FPM (multiversión):
    # <FilesMatch \.php$>
    #     SetHandler "proxy:unix:/run/php/php8.3-fpm.sock|fcgi://localhost"
    # </FilesMatch>

    # Log sin query string para que el token no quede registrado
    LogFormat "%{X-Forwarded-For}i %l %u %t \"%m %U %H\" %>s %b" fotos
    CustomLog ${APACHE_LOG_DIR}/fotos_access.log fotos
    ErrorLog  ${APACHE_LOG_DIR}/fotos_error.log
</VirtualHost>
```

```bash
a2ensite fotos && apachectl configtest && systemctl reload apache2
```

`SetEnv` llega a PHP tanto con mod_php como con PHP-FPM. Si prefieres no ponerlo en el vhost, copia `config.example.php` como `config.php` en la raíz del repo.

## Ajustes opcionales

- **Subida más rápida:** el bloque se ajusta a los límites de PHP (con los valores por defecto queda en 2 MB; el máximo es 8 MB). Para usar bloques de 8 MB, en el pool de FPM o en `public/.user.ini`:
  ```ini
  upload_max_filesize = 10M
  post_max_size = 12M
  ```
- **HAProxy / WAF:** cada petición pesa como máximo un bloque más unos KB. Con ModSecurity, `SecRequestBodyLimit` tiene que ser mayor que el bloque.

## Administración

- **Borrar un archivo:** elimina `data/orig/NOMBRE`, `data/thumb/NOMBRE.jpg` y su línea en `data/index.jsonl`.
- **Respaldo:** basta con la carpeta `data/`.
- **Cambiar el link:** cambia `FOTOS_KEY` y recarga Apache. El link anterior deja de funcionar.
- Las subidas incompletas (`data/tmp/*.part`) se limpian solas después de 24 h.

## Notas

- El link es la credencial: quien lo tenga puede ver, descargar y subir. Por web nadie puede borrar.
- Los videos HEVC de iPhone (`.mov`) se reproducen en Safari y en equipos con soporte HEVC. En otros navegadores puede que solo se puedan descargar.

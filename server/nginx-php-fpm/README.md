# StackCAD mit dem Docker-Image `richarvey/nginx-php-fpm` (z. B. unter Unraid)

Dieses Image ignoriert `.htaccess` (kein Apache) und liest PHP-Werte am besten über
**Umgebungsvariablen**. NGINX ist dort standardmäßig auf **100 MB pro Anfrage** begrenzt.

## 1. PHP-Werte über Umgebungsvariablen (Unraid: Container bearbeiten → „Add another Path, Port, Variable…“ → Variable)

| Variable                  | Wert   | Bedeutung                       |
|---------------------------|--------|---------------------------------|
| `PHP_MEM_LIMIT`           | `256`  | memory_limit = 256M             |
| `PHP_POST_MAX_SIZE`       | `1100` | post_max_size = 1100M           |
| `PHP_UPLOAD_MAX_FILESIZE` | `1100` | upload_max_filesize = 1100M     |

Nur die Zahl eintragen – das „M“ hängt das Image selbst an. Danach den Container neu starten.

## 2. NGINX-Grenze anheben

Das Image übernimmt beim Start eigene Konfigurationsdateien aus dem Webroot:

```
/var/www/html/conf/nginx/nginx.conf       → ersetzt /etc/nginx/nginx.conf
/var/www/html/conf/nginx/nginx-site.conf  → ersetzt die Site-Konfiguration
```

Also den Ordner **`conf/`** aus diesem Verzeichnis in den Webroot des Containers kopieren
(der Unraid-Ordner, der auf `/var/www/html` gemappt ist) und den Container **neu starten**.

Die Dateien entsprechen der Original-Konfiguration des Images, geändert ist nur (markiert mit „StackCAD“):

- `client_max_body_size 1024m` statt 100m, längere Zeitlimits für große Uploads
- komprimierte Übertragung (gzip) für HTML, JavaScript und Projektdateien
- `conf/`, halbfertige Uploads und `.md`-Dateien sind gesperrt, keine Verzeichnis-Listings
- richtige Typen und „immer frisch prüfen“ für Manifest und Service Worker (Web-App)

Liegt StackCAD nicht direkt in `/var/www/html`, sondern in einem Unterordner, in `nginx-site.conf`
die Pfade `/conf/` und `/projects/` entsprechend anpassen (z. B. `/stackcad/projects/`).
Mit der Variable `WEBROOT` darf dann nicht gearbeitet werden – sie wird von dieser Datei überschrieben.

## 3. Reverse Proxy davor?

Steht ein Proxy davor (Nginx Proxy Manager, SWAG, Traefik …), braucht **auch der** eine höhere Grenze,
z. B. im Nginx Proxy Manager beim Proxy-Host unter „Advanced“: `client_max_body_size 1024m;`

## Prüfen

Kurz eine Datei `info.php` mit `<?php echo ini_get('post_max_size'), ' ', ini_get('memory_limit');`
in den Webroot legen und aufrufen (erwartet: `1100M 256M`), danach wieder löschen.

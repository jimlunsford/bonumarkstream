# Nginx deployment

Bonumark Stream supports Nginx with PHP-FPM when the server provides the same two guarantees supplied by the bundled Apache/LiteSpeed `.htaccess` files:

1. Bonumark clean routes are mapped to `index.php` with the correct `__bonumark_route` values.
2. Private application storage and shipped CLI tools are not reachable over HTTP.

The package includes [`bonumark-stream-nginx.conf`](bonumark-stream-nginx.conf) as a maintained starting point.

## What to change

Do not copy the example unchanged. Set the values that belong to the host:

- `server_name`
- `root`
- `fastcgi_pass`
- TLS/certificate directives
- `client_max_body_size` when the intended upload policy differs from the example
- log paths or other host policy, when needed

Nginx can reject a request before PHP sees it. Keep `client_max_body_size` above the intended Bonumark media file limit and large enough for multipart request overhead. **Admin → System → System Check → Media upload ceiling** reports the PHP/Bonumark limit, but PHP cannot detect a lower reverse-proxy or web-server request ceiling.

### Imports larger than `client_max_body_size`

An import file larger than `client_max_body_size` does not need a larger limit: put it in the private import folder, `_bonumark_stream/imports/`, with FTP or SFTP and choose it in **Admin → System → Import**. See [Importers](../IMPORTERS.md#import-folder). Admin → System → Import shows the PHP upload limit it detects; it cannot see the Nginx limit.

Without further configuration, a browser upload over `client_max_body_size` ends on Nginx's plain `413 Request Entity Too Large` page. The example includes an optional `location = /admin/import.php` block that sends that refusal back to Admin → System → Import with an explanation. It uses the same PHP-FPM listener as the main PHP location; keep their `fastcgi_pass` values the same. For a site in a folder, prefix both its path and its `error_page` target, as in `location = /blog/admin/import.php` and `error_page 413 /blog/admin/import.php?upload=too-large;`.

The example assumes Bonumark is installed at the document root of its own virtual host. For a subdirectory install, prefix the route and deny locations with that subdirectory or use a dedicated virtual host. For a site in `/blog`, that means `rewrite ^/blog/feed\.xml$ /blog/index.php?__bonumark_route=feed&feed_type=root last;` for each route, `location /blog/ { try_files $uri $uri/ /blog/index.php?$query_string; }`, and `/blog/` in front of the `_bonumark_stream`, `scripts`, `media`, `assets/themes`, and Admin partials locations, as in `location ~ ^/blog/admin/_[^/]*\.php$`.

## Required protections

At minimum, Nginx must reject direct HTTP access to:

- `/_bonumark_stream/`
- `/scripts/`
- hidden files such as `.gitignore` and `.htaccess`
- Admin partials, the `admin/_*.php` files that Admin pages include, such as `/admin/_layout.php`

The Admin partials location matches only `_*.php` files in `admin/`; a file whose name starts with an underscore elsewhere on the site is not affected. Admin partials also refuse a direct request themselves, so a configuration without that location still answers `403` for them.

The example serves `/media/` and `/assets/themes/` as static files only, never through PHP, and refuses any name in them that holds a script extension anywhere, such as `shell.php`, `report.php.pdf`, or `style.php.css`: `.php`, `.php3` to `.php8`, `.phtml`, `.pht`, `.phps`, `.phar`, `.cgi`, and `.pl`. Keep those two refusals before the `/media/` and `/assets/themes/` locations. A server block made from an earlier example refuses only names in `/media/` that end in `.php`, `.phtml`, or `.phar`, with or without a digit after `.php`; copy the two `location` blocks from the current example.

After configuration, these checks should not return HTTP 200:

```sh
curl -sS -o /dev/null -w "%{http_code}\n" https://example.com/_bonumark_stream/VERSION
curl -sS -o /dev/null -w "%{http_code}\n" https://example.com/scripts/run-migrations.php
curl -sS -o /dev/null -w "%{http_code}\n" https://example.com/admin/_layout.php
```

HTTP `403` or a deliberately protected `404` is acceptable.

## Required routing checks

At minimum, verify:

```sh
curl -sS -o /dev/null -w "%{http_code}\n" https://example.com/
curl -sS -o /dev/null -w "%{http_code}\n" https://example.com/stream
curl -sS -o /dev/null -w "%{http_code}\n" https://example.com/feed.xml
```

The home page and `/stream` should return HTTP 200 on a working site. Feed behavior depends on site state but must route through Bonumark rather than an Nginx filesystem 404.

## Authentication and federation headers

The Remote Posting API uses bearer authentication. The example explicitly forwards the incoming `Authorization` header to PHP-FPM:

```nginx
fastcgi_param HTTP_AUTHORIZATION $http_authorization;
```

Keep this directive if Remote Posting is used.

ActivityPub inbox verification also depends on `Signature` or `Signature-Input`, plus `Digest` or `Content-Digest`. The example explicitly forwards those headers to PHP-FPM:

```nginx
fastcgi_param HTTP_SIGNATURE $http_signature;
fastcgi_param HTTP_SIGNATURE_INPUT $http_signature_input;
fastcgi_param HTTP_DIGEST $http_digest;
fastcgi_param HTTP_CONTENT_DIGEST $http_content_digest;
```

Keep the original `Host`, `Content-Type`, and `Content-Length` request values as well. Nginx normally passes them through the standard FastCGI parameters, but a reverse proxy or customized include must not remove or rewrite them. Bonumark rejects an inbox request when the signed host, body length, or digest no longer matches what PHP receives.

## Behind a reverse proxy or load balancer

When Nginx sits behind a CDN, another proxy, or a load balancer, restore each visitor's address with `ngx_http_realip_module` (`set_real_ip_from`, `real_ip_header X-Forwarded-For`, `real_ip_recursive on`), so Bonumark's rate limits count each visitor by their own address. [Behind a reverse proxy or load balancer](../INSTALL.md#behind-a-reverse-proxy-or-load-balancer) in the install guide has the example and the `trusted_proxies` setting for hosts where the server configuration cannot be changed.

## File permissions

Nginx does not require the PHP-FPM user to own Bonumark application code. A locked-down deployment can keep package-managed software read-only to PHP while granting PHP write access only to the runtime paths reported by **Admin → System → System Check**.

In that model:

- normal publishing remains supported;
- web-based software upgrades report that the owner-run CLI workflow is available;
- Admin theme ZIP installation may also require manual deployment if the theme directories are read-only.

Do not make the whole application tree writable merely to silence those capability warnings. For software updates with shell access, run `php scripts/deploy-update.php /path/to/release.zip` as the application owner. Use the [manual software deployment](MANUAL-DEPLOYMENT.md) fallback when shell access is unavailable, and use the [manual theme deployment](MANUAL-THEME-DEPLOYMENT.md) workflow when theme installation is intentionally locked.

## Validate from Bonumark

After installing or changing the Nginx configuration, open **Admin → System → System Check**. Confirm that:

- **Web server** identifies Nginx;
- **Private folder exposure** passes;
- **Public URL mode** passes;
- all required runtime directories pass.

Capability warnings for web-based upgrades or theme ZIP installation can be intentional on a locked-down deployment; the owner-run CLI software upgrade remains supported.

# ladramexico.com

Sitio estático de Ladra México, la comunidad de dueños de perros en México. Versión 2.3 (30-dic-2026).

El contenido de este repositorio es el sitio ya generado, listo para la raíz del dominio. La fuente (contenido.py, sitio.json, estilo.css, build.py y el catálogo de razas) está en Drive, carpeta 02.05.13.04 Fuente.

Cada push a `main` arma el paquete para el servidor con GitHub Actions (pestaña Actions, sección Artifacts).

## IndexNow
El archivo `<clave>.txt` de la raíz (32 caracteres, con la misma clave adentro) permite avisar a Bing y a otros buscadores cuando cambia una página. Es público por diseño; no hay que borrarlo ni renombrarlo. Protocolo: https://www.indexnow.org/documentation

## Formulario de sugerencias
`sugerencias/index.php` es la única página con programa. Manda cada mensaje a guau@ladramexico.com con la función de correo del servidor y no guarda nada. Los campos no deben llevar `https://`: el servidor (mod_security) rechaza el envío; la página lo quita sola y, si no puede, `.htaccess` muestra `no-paso.html`.

<?php
// Formulario de sugerencias de ladramexico.com. No guarda los mensajes: los manda por correo.
const DESTINO = 'guau@ladramexico.com';
const REMITENTE = 'avisos@ladramexico.com';
const TIPOS = [
    'error' => 'Encontré un error',
    'raza' => 'Falta una raza',
    'seccion' => 'Me gustaría una sección o guía nueva',
    'otro' => 'Otra cosa',
];

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
mb_internal_encoding('UTF-8');

function campo(string $nombre): string
{
    $valor = $_POST[$nombre] ?? '';
    if (! is_string($valor) || ! mb_check_encoding($valor, 'UTF-8')) {
        return '';
    }
    $valor = str_replace(["\r\n", "\r"], "\n", $valor);

    return trim((string) preg_replace('/[^\P{C}\n\t]/u', '', $valor));
}

function e(string $texto): string
{
    return htmlspecialchars($texto, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** La página del sitio desde la que llegó la persona, para que no tenga que escribirla. */
function paginaDeOrigen(): string
{
    $origen = parse_url((string) ($_SERVER['HTTP_REFERER'] ?? ''));
    $sitio = explode(':', (string) ($_SERVER['HTTP_HOST'] ?? ''))[0];
    $ruta = $origen['path'] ?? '';
    if (($origen['host'] ?? '') !== $sitio || ! preg_match('#^/[a-z0-9/_-]{2,150}$#i', $ruta) || strpos($ruta, '/sugerencias') === 0 || $ruta === '/contacto/') {
        return '';
    }

    return 'ladramexico.com'.$ruta;
}

/** Freno contra envíos en serie: 5 por hora desde una misma conexión y 100 por día en total. */
function pasaElFreno(): bool
{
    $archivo = @fopen(sys_get_temp_dir().'/ladramx-sugerencias-'.md5(__DIR__).'.json', 'c+');
    if (! $archivo || ! flock($archivo, LOCK_EX)) {
        return true;
    }
    @chmod(stream_get_meta_data($archivo)['uri'], 0600);
    $datos = json_decode((string) stream_get_contents($archivo), true);
    $hoy = date('Y-m-d');
    if (! is_array($datos) || ($datos['dia'] ?? '') !== $hoy) {
        $datos = ['dia' => $hoy, 'sal' => bin2hex(random_bytes(16)), 'envios' => []];
    }
    // La dirección de la conexión no se guarda: solo una huella que cambia cada día.
    $huella = hash_hmac('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? ''), $datos['sal']);
    $recientes = array_filter($datos['envios'], fn ($envio) => $envio[0] === $huella && $envio[1] > time() - 3600);
    $pasa = count($recientes) < 5 && count($datos['envios']) < 100;
    if ($pasa) {
        $datos['envios'][] = [$huella, time()];
        rewind($archivo);
        ftruncate($archivo, 0);
        fwrite($archivo, (string) json_encode($datos));
    }
    fclose($archivo);

    return $pasa;
}

function mandar(string $tipo, string $pagina, string $mensaje, string $correo): bool
{
    if (! function_exists('mail')) {
        return false;
    }
    $asunto = 'Sugerencia del sitio: '.TIPOS[$tipo];
    $texto = "Llegó un mensaje por el formulario de https://ladramexico.com/sugerencias/\n\n"
        .'Qué es: '.TIPOS[$tipo]."\n"
        .'Página: '.($pagina !== '' ? $pagina : 'no la indicó')."\n"
        .'Correo para contestar: '.($correo !== '' ? $correo : 'no lo dejó')."\n\n"
        ."Mensaje:\n".$mensaje."\n";
    $cabeceras = [
        'From' => 'Ladra Mexico <'.REMITENTE.'>',
        'MIME-Version' => '1.0',
        'Content-Type' => 'text/plain; charset=UTF-8',
        'Content-Transfer-Encoding' => 'base64',
    ];
    if ($correo !== '') {
        $cabeceras['Reply-To'] = $correo;
    }

    return @mail(DESTINO, mb_encode_mimeheader($asunto, 'UTF-8', 'B', "\r\n"), chunk_split(base64_encode($texto)), $cabeceras, '-f'.REMITENTE);
}

$enviado = isset($_GET['enviado']);
$errores = [];
$fallo = '';
$tipo = isset($_GET['tipo']) && is_string($_GET['tipo']) && isset(TIPOS[$_GET['tipo']]) ? $_GET['tipo'] : '';
$pagina = paginaDeOrigen();
$mensaje = '';
$correo = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $enviado = false;
    $tipo = campo('tipo');
    $pagina = (string) preg_replace('/\s+/u', ' ', campo('pagina'));
    $mensaje = campo('mensaje');
    $correo = campo('correo');

    if (! isset(TIPOS[$tipo])) {
        $tipo = '';
        $errores['tipo'] = 'Elige qué nos quieres decir.';
    }
    if (mb_strlen($pagina) > 200) {
        $errores['pagina'] = 'Es muy largo: usa hasta 200 caracteres.';
    }
    if (mb_strlen($mensaje) < 10) {
        $errores['mensaje'] = $mensaje === '' ? 'Escribe tu mensaje.' : 'Cuéntanos un poco más: al menos 10 caracteres.';
    } elseif (mb_strlen($mensaje) > 2000) {
        $errores['mensaje'] = 'Es muy largo: usa hasta 2,000 caracteres. Lleva '.number_format(mb_strlen($mensaje)).'.';
    }
    if ($correo !== '' && (strlen($correo) > 200 || ! filter_var($correo, FILTER_VALIDATE_EMAIL))) {
        $errores['correo'] = 'Ese correo no está completo. Ejemplo: nombre@correo.com. También puedes dejarlo vacío.';
    }

    if ($errores) {
        http_response_code(422);
    } else {
        $trampa = campo('sitio_web') !== '';
        if (! $trampa && ! pasaElFreno()) {
            http_response_code(429);
            $fallo = 'Ya recibimos varios mensajes seguidos y pusimos una pausa.';
        } elseif (! $trampa && ! mandar($tipo, $pagina, $mensaje, $correo)) {
            error_log('Formulario de sugerencias: el servidor no aceptó el correo.');
            http_response_code(503);
            $fallo = 'Tu mensaje no salió por una falla nuestra.';
        } else {
            header('Location: /sugerencias/?enviado=1#formulario', true, 303);
            exit;
        }
    }
}

/** Atributos de un campo cuando tiene error, para que lo anuncie un lector de pantalla. */
function marca(array $errores, string $id, string $ayuda = ''): string
{
    $describe = trim($ayuda.(isset($errores[$id]) ? ' '.$id.'-error' : ''));

    return ($describe !== '' ? ' aria-describedby="'.$describe.'"' : '').(isset($errores[$id]) ? ' aria-invalid="true"' : '');
}

function avisoDeError(array $errores, string $id): string
{
    return isset($errores[$id]) ? '<p class="error" id="'.$id.'-error">'.e($errores[$id]).'</p>' : '';
}
?>
<!DOCTYPE html>
<html lang="es-MX">
<head>
<script async src="https://www.googletagmanager.com/gtm.js?id=GTM-TBZD9VJR"></script>
<script>
  window.dataLayer = window.dataLayer || [];
  function gtag(){dataLayer.push(arguments);}
  gtag('js', new Date());
</script>
<script type="text/javascript">
  (function(c,l,a,r,i,t,y){
    c[a]=c[a]||function(){(c[a].q=c[a].q||[]).push(arguments)};
    t=l.createElement(r);t.async=1;t.src="https://www.clarity.ms/tag/"+i;
    y=l.getElementsByTagName(r)[0];y.parentNode.insertBefore(t,y);
  })(window, document, "clarity", "script", "zwe5rh8p8l");
</script>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Sugerencias y errores | Ladra México</title>
<meta name="description" content="Con este formulario avisas de un error, propones una raza que falta o sugieres una sección o una guía. No necesitas cuenta y tu correo es opcional.">
<link rel="canonical" href="https://ladramexico.com/sugerencias/">
<meta property="og:title" content="Sugerencias y errores | Ladra México">
<meta property="og:description" content="Con este formulario avisas de un error, propones una raza que falta o sugieres una sección o una guía. No necesitas cuenta y tu correo es opcional.">
<meta property="og:url" content="https://ladramexico.com/sugerencias/">
<meta property="og:locale" content="es_MX">
<meta property="og:type" content="website">
<meta property="og:image" content="https://ladramexico.com/img/og.png">
<link rel="icon" href="../favicon.ico">
<link rel="stylesheet" href="../style.css?v=2.3">
<script type="application/ld+json">{"@context": "https://schema.org", "@graph": [{"@type": "Organization", "@id": "https://ladramexico.com/#org", "name": "Ladra México", "url": "https://ladramexico.com", "description": "Ladra México es la comunidad de dueños de perros en México.", "legalName": "AB Consultoría de Negocios, S.A. de C.V.", "logo": "https://ladramexico.com/img/logo.svg", "email": "guau@ladramexico.com", "areaServed": "México", "foundingDate": "2026-12-13", "disambiguatingDescription": "Ladra México es una comunidad y un sitio de información para dueños de perros. No tiene relación con empresas, marcas ni tiendas de alimento para mascotas de nombre parecido, y no vende alimento ni productos.", "alternateName": ["ladramexico.com"], "sameAs": ["https://www.facebook.com/ladramexicomx", "https://www.instagram.com/ladramexicomx/", "https://www.youtube.com/@ladramexicomx", "https://www.tiktok.com/@ladramexicomx", "https://www.linkedin.com/company/ladra-mexico/", "https://whatsapp.com/channel/0029VbEJTbk8PgsGJ1H3Wf2x"]}, {"@type": "WebPage", "@id": "https://ladramexico.com/sugerencias/", "url": "https://ladramexico.com/sugerencias/", "name": "Sugerencias y errores | Ladra México", "description": "Con este formulario avisas de un error, propones una raza que falta o sugieres una sección o una guía. No necesitas cuenta y tu correo es opcional.", "inLanguage": "es-MX", "dateModified": "2026-12-30", "isPartOf": {"@type": "WebSite", "name": "Ladra México", "url": "https://ladramexico.com"}}, {"@type": "BreadcrumbList", "itemListElement": [{"@type": "ListItem", "position": 1, "name": "Inicio", "item": "https://ladramexico.com"}, {"@type": "ListItem", "position": 2, "name": "Sugerencias y errores", "item": "https://ladramexico.com/sugerencias/"}]}]}</script>
</head>
<body>
<header class="top"><div class="wrap"><a class="brand" href="../"><img src="../img/logo.svg" alt="Ladra México" width="96" height="40"></a>
<nav><ul><li><a href="../razas/">Razas</a></li><li><a href="../que-raza-me-conviene/">¿Qué raza me conviene?</a></li><li><a href="../guias/">Guías</a></li><li><a href="../exposiciones/">Exposiciones</a></li><li><a href="../directorio/">Directorio</a></li></ul></nav><a class="btn" href="../comunidad/">Únete a la comunidad</a></div></header>
<main>
<section class="page-head"><div class="wrap">
<nav class="migas" aria-label="Ruta de navegación"><a href="../">Inicio</a> › Sugerencias y errores</nav>
<h1>¿Viste un error o tienes una sugerencia?</h1>
<p class="answer">Con este formulario avisas de un error, propones una raza que falta o sugieres una sección o una guía. No necesitas cuenta y tu correo es opcional.</p>
<p class="updated">Actualizado el <time datetime="2026-12-30">30 de diciembre de 2026</time>.</p>
</div></section>
<section class="band" id="formulario"><div class="wrap">
<?php if ($enviado) { ?>
<h2>Gracias, tu mensaje ya salió</h2>
<p role="status">Le llega al equipo editorial de Ladra México. Si nos dejaste tu correo, ahí te contestamos cuando haga falta.</p>
<p><a class="btn" href="../razas/">Ver las razas</a></p>
<p><a href="../sugerencias/">Enviar otra sugerencia</a></p>
<?php } else { ?>
<h2>Cuéntanos</h2>
<?php if ($errores) { ?>
<p class="aviso-error" role="alert"><strong>Tu mensaje todavía no se envía.</strong> <?= count($errores) === 1 ? 'Falta corregir un dato, marcado abajo.' : 'Falta corregir '.count($errores).' datos, marcados abajo.' ?></p>
<?php } elseif ($fallo !== '') { ?>
<p class="aviso-error" role="alert"><strong><?= e($fallo) ?></strong> Lo que escribiste sigue abajo. Inténtalo más tarde o mándalo a <a href="mailto:guau@ladramexico.com">guau@ladramexico.com</a>.</p>
<?php } ?>
<form class="formulario" method="post" action="/sugerencias/#formulario" novalidate data-clarity-mask="true">
<div class="campo">
<label for="tipo">¿Qué nos quieres decir?</label>
<select id="tipo" name="tipo" required<?= marca($errores, 'tipo') ?>>
<option value="">Elige una opción</option>
<?php foreach (TIPOS as $clave => $nombre) { ?>
<option value="<?= $clave ?>"<?= $tipo === $clave ? ' selected' : '' ?>><?= e($nombre) ?></option>
<?php } ?>
</select>
<?= avisoDeError($errores, 'tipo') ?>
</div>
<div class="campo">
<label for="pagina">¿En qué página? (opcional)</label>
<p class="ayuda" id="pagina-ayuda">Su nombre o su dirección, sin https:// al principio. Ejemplo: ladramexico.com/razas/pug</p>
<input id="pagina" name="pagina" type="text" maxlength="200" autocapitalize="none" value="<?= e($pagina) ?>"<?= marca($errores, 'pagina', 'pagina-ayuda') ?>>
<?= avisoDeError($errores, 'pagina') ?>
</div>
<div class="campo">
<label for="mensaje">Tu mensaje</label>
<p class="ayuda" id="mensaje-ayuda">Si es un error, dinos qué dice y qué debería decir. Si sabes de dónde sale el dato, mejor. Hasta 2,000 caracteres.</p>
<textarea id="mensaje" name="mensaje" rows="7" maxlength="2000" required<?= marca($errores, 'mensaje', 'mensaje-ayuda') ?>><?= e($mensaje) ?></textarea>
<?= avisoDeError($errores, 'mensaje') ?>
</div>
<div class="campo">
<label for="correo">Tu correo (opcional)</label>
<p class="ayuda" id="correo-ayuda">Solo si quieres que te contestemos. No te mandamos publicidad.</p>
<input id="correo" name="correo" type="email" maxlength="200" autocomplete="email" value="<?= e($correo) ?>"<?= marca($errores, 'correo', 'correo-ayuda') ?>>
<?= avisoDeError($errores, 'correo') ?>
</div>
<div class="trampa" aria-hidden="true">
<label for="sitio_web">Deja este campo vacío</label>
<input id="sitio_web" name="sitio_web" type="text" tabindex="-1" autocomplete="off" value="">
</div>
<p class="nota"><strong>Aviso de privacidad simplificado.</strong> AB Consultoría de Negocios, S.A. de C.V. (ABCon), con domicilio en Avenida Vía Gustavo Baz Prada número 47, interior L 3, colonia Xocoyahualco, Tlalnepantla de Baz, Estado de México, C.P. 54080, es responsable de los datos que nos da en este formulario: su mensaje y, si lo escribe, su correo electrónico. No incluya datos sensibles. Los usaremos solo para atender y responder su mensaje; no para enviarle publicidad. Puede ejercer sus derechos ARCO en <a href="mailto:privacidad@abcon.mx">privacidad@abcon.mx</a>. Consulte el aviso integral en <a href="/aviso-de-privacidad/">ladramexico.com/aviso-de-privacidad</a>.</p>
<button class="btn" type="submit">Enviar mensaje</button>
</form>
<script>
// El servidor rechaza los envíos con «https://»: se quita antes de mandar.
document.querySelector('.formulario').addEventListener('submit', function () {
  ['pagina', 'mensaje'].forEach(function (id) {
    var campo = document.getElementById(id);
    campo.value = campo.value.replace(/\b(https?|ftp):\/\//gi, '');
  });
});
</script>
<?php } ?>
</div></section>
<section class="band"><div class="wrap"><h2>¿Ofreces un servicio para perros?</h2><p>No uses este formulario: <a href="https://ladramexico.com/directorio/registrar-mi-servicio">registra tu servicio en el directorio</a>. Es gratis.</p></div></section>
</main>
<footer><div class="wrap"><p><strong>Ladra México</strong>. Ladra México es la comunidad de dueños de perros en México.</p>
<p class="contacto"><a href="mailto:guau@ladramexico.com">guau@ladramexico.com</a></p>
<p class="contacto"><a href="https://whatsapp.com/channel/0029VbEJTbk8PgsGJ1H3Wf2x" rel="noopener">Canal de WhatsApp</a> · <a href="https://www.facebook.com/ladramexicomx" rel="noopener">Facebook</a> · <a href="https://www.instagram.com/ladramexicomx/" rel="noopener">Instagram</a> · <a href="https://www.youtube.com/@ladramexicomx" rel="noopener">YouTube</a> · <a href="https://www.tiktok.com/@ladramexicomx" rel="noopener">TikTok</a> · <a href="https://www.linkedin.com/company/ladra-mexico/" rel="noopener">LinkedIn</a></p>
<ul><li><a href="../quienes-somos/">Quiénes somos</a></li><li><a href="../como-hacemos-el-contenido/">Cómo hacemos el contenido</a></li><li><a href="../datos-oficiales/">Datos oficiales</a></li><li><a href="../preguntas-frecuentes/">Preguntas frecuentes</a></li><li><a href="../contacto/">Contacto</a></li><li><a href="../sugerencias/">Sugerencias y errores</a></li><li><a href="../aviso-de-privacidad/">Aviso de privacidad</a></li></ul></div></footer>
</body>
</html>

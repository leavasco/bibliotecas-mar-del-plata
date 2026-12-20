<?php
/**
 * Puente entre la página amigable y el catálogo municipal de Mar del Plata.
 *
 *   api.php?action=search&q=novela+suspenso      -> resultados normalizados
 *   api.php?action=ficha&mfn=209668               -> ficha completa (ISBN, materias, bibliotecas con nombre)
 *   api.php?action=cover&isbn=...&title=...&author=... -> URL de portada (Open Library / Google Books)
 *
 * Correr desde una máquina con IP de Argentina: el catálogo está detrás de
 * Cloudflare y suele bloquear IPs de servidores en la nube.
 */

declare(strict_types=1);

require __DIR__ . '/config.php';

header('Content-Type: application/json; charset=utf-8');

if (!is_dir(CACHE_DIR)) {
    mkdir(CACHE_DIR, 0775, true);
}

$action = $_GET['action'] ?? '';

try {
    switch ($action) {
        case 'search':
            $q = trim((string)($_GET['q'] ?? ''));
            if ($q === '' || mb_strlen($q) > 120) {
                responder(['error' => 'Búsqueda vacía o demasiado larga'], 400);
            }
            $filtro = (string)($_GET['filter'] ?? 'all');
            if (!in_array($filtro, FILTROS_PERMITIDOS, true)) {
                $filtro = 'all';
            }
            responder(buscar($q, $filtro));

        case 'ficha':
            $mfn = (string)($_GET['mfn'] ?? '');
            if (!ctype_digit($mfn)) {
                responder(['error' => 'mfn inválido'], 400);
            }
            responder(ficha($mfn));

        case 'bibliotecas':
            // Nombre, dirección, teléfono, coordenadas y si está abierta (ficha y mapa).
            $nombres = nombresBibliotecas();
            $estado = leerCache('bibliotecas_estado', PHP_INT_MAX) ?? [];
            $salida = [];
            foreach ($nombres + BIBLIOTECAS_INFO as $id => $_) {
                $salida[$id] = ['nombre' => BIBLIOTECAS[$id] ?? $nombres[$id] ?? null, 'abierta' => abiertaSegunConfig($id, $estado[$id] ?? null)]
                    + (BIBLIOTECAS_INFO[$id] ?? []);
            }
            responder($salida);

        case 'cover':
            $isbn   = preg_replace('/[^0-9Xx]/', '', (string)($_GET['isbn'] ?? ''));
            $titulo = trim((string)($_GET['title'] ?? ''));
            $autor  = trim((string)($_GET['author'] ?? ''));
            if ($titulo === '' && $isbn === '') {
                responder(['error' => 'Falta el título o el ISBN'], 400);
            }
            responder(['url' => portada($isbn, $titulo, $autor)]);

        default:
            responder(['error' => 'Acción desconocida'], 400);
    }
} catch (Throwable $e) {
    error_log('[catalogo] ' . $e->getMessage());
    responder(['error' => 'No pude consultar el catálogo ahora'], 502);
}

/* ---------------------------------------------------------------- búsqueda */

function buscar(string $q, string $filtro): array
{
    $claveCache = 'search2_' . md5($filtro . '|' . mb_strtolower($q));   // v2: autores y editorial
    if ($hit = leerCache($claveCache, CACHE_TTL_BUSQUEDA)) {
        return $hit;
    }

    $body = http_build_query(['filter' => $filtro, 'equation' => $q]);
    $raw  = postCatalogo($body);
    $json = json_decode($raw, true);

    // Si no vino JSON, la sesión probablemente venció: la renuevo y reintento una vez.
    if (!is_array($json) || !isset($json['results'])) {
        renovarSesion();
        $raw  = postCatalogo($body);
        $json = json_decode($raw, true);
        if (!is_array($json) || !isset($json['results'])) {
            throw new RuntimeException('Respuesta inesperada: ' . substr($raw, 0, 200));
        }
    }

    $nombres = nombresBibliotecas();
    $libros  = array_map(fn($r) => normalizar($r, $nombres), $json['results']);
    $salida = ['total' => (int)($json['total'] ?? count($libros)), 'libros' => $libros];

    guardarCache($claveCache, $salida);
    return $salida;
}

function normalizar(array $r, array $nombres = []): array
{
    // "Rey de Picas : una novela de suspenso" -> título y subtítulo
    $partes    = preg_split('/\s+:\s+/u', (string)$r['titulo'], 2);
    $ids       = array_values(array_filter((array)$r['bibliotecas'], fn($id) => (int)$id !== -1));
    $anio      = (int)($r['fecha_edicion'] ?? 0);

    // Si fecha_edicion viene en 0, intento sacar el año de "edicion" (ej. "c1988").
    if ($anio === 0 && preg_match('/(1[5-9]\d\d|20\d\d)/', (string)$r['edicion'], $m)) {
        $anio = (int)$m[1];
    }

    return [
        'mfn'         => (string)$r['mfn'],
        'titulo'      => trim($partes[0]),
        'subtitulo'   => isset($partes[1]) ? trim($partes[1]) : null,
        'autor'       => autorLegible((string)$r['autor']),
        'autores'     => autoresLegibles((string)$r['autor']),
        'autorOrig'   => trim((string)$r['autor']),
        'edicion'     => preg_replace('/\s+/', ' ', trim((string)$r['edicion'])),
        'editorial'   => editorialDe((string)$r['edicion']),
        'anio'        => $anio ?: null,
        'idioma'      => $r['idioma'] ?? null,
        'soporte'     => $r['soporte'] ?? null,
        'signatura'   => preg_replace('/\s+/', ' ', trim((string)$r['signatura'])),
        'bibliotecas' => array_map(fn($id) => [
            'id'     => (int)$id,
            'nombre' => BIBLIOTECAS[(int)$id] ?? $nombres[(int)$id] ?? ('Biblioteca ' . (int)$id),
        ], $ids),
    ];
}

/**
 * "Orwell, George ; Eco, Umberto" -> ["George Orwell", "Umberto Eco"].
 * Los autores vienen separados por ";" y cada uno como "Apellido, Nombre" (a veces con
 * fechas al final: "Orwell, George, 1903-1950").
 */
function autoresLegibles(string $a): array
{
    $salida = [];
    foreach (preg_split('/\s*;\s*/u', trim($a)) as $uno) {
        $uno = trim(preg_replace('/,\s*[\d\-? ]+$/u', '', $uno));
        if ($uno === '') {
            continue;
        }
        if (preg_match('/^([^,]+),\s*(.+)$/u', $uno, $m)) {
            $uno = trim($m[2]) . ' ' . trim($m[1]);
        }
        $salida[] = $uno;
    }
    return $salida;
}

/** "Orwell, George ; Eco, Umberto" -> "George Orwell, Umberto Eco" */
function autorLegible(string $a): string
{
    return implode(', ', autoresLegibles($a));
}

/**
 * Editorial del pie de imprenta: "Buenos Aires : Booket, 2012" -> "Booket".
 * "[s.n.]" (sin nombre) o un pie sin " : " devuelven null.
 */
function editorialDe(?string $imprenta): ?string
{
    $imprenta = preg_replace('/\s+/u', ' ', trim((string)$imprenta));
    if (!preg_match('/:\s*(.+)$/u', $imprenta, $m)) {
        return null;
    }
    // Saco el año del final (", 2012", ", c1999", ", [19--]").
    $ed = preg_replace('/,\s*[^,]*\d[^,]*$/u', '', $m[1]);
    $ed = trim($ed, " 	[]");
    return ($ed === '' || preg_match('/^s\.\s*n\.?$/iu', $ed)) ? null : $ed;
}

/* ------------------------------------------------------------------ ficha */

function ficha(string $mfn): array
{
    $clave = 'ficha2_' . $mfn;   // v2: incluye 'abierta' por biblioteca
    if ($hit = leerCache($clave, CACHE_TTL_FICHA)) {
        $hit['editorial'] ??= editorialDe($hit['imprenta'] ?? null);   // fichas guardadas antes de este campo
        // Lo que config.php diga de cada biblioteca (nombre, abierta/cerrada) vale también para fichas guardadas.
        foreach ($hit['bibliotecas'] ?? [] as $i => $b) {
            $hit['bibliotecas'][$i]['abierta'] = abiertaSegunConfig((int)$b['id'], $b['abierta'] ?? true);
            $hit['bibliotecas'][$i]['nombre']  = BIBLIOTECAS[(int)$b['id']] ?? $b['nombre'];
        }
        return $hit;
    }

    // El campo es "MFN" en mayúsculas (con "mfn" el catálogo falla con: Undefined array key "MFN").
    // Si no trae datos, renuevo la sesión y pruebo una vez más.
    $json = null;
    foreach ([true, false] as $primerIntento) {
        $json = decodificar(postCatalogo(http_build_query(['MFN' => $mfn]), 'searchMFN.php'));
        if (esFicha($json)) {
            break;
        }
        if ($primerIntento) {
            renovarSesion();
        }
    }
    if (!esFicha($json)) {
        throw new RuntimeException("Ficha $mfn sin datos reconocibles");
    }

    // La respuesta es una lista de {key, value|values}; la paso a campos con nombre.
    $campos = [];
    foreach ($json as $item) {
        if (isset($item['key'])) {
            $campos[mb_strtolower((string)$item['key'])] = $item['values'] ?? $item['value'] ?? null;
        }
    }

    $bibliotecas = [];
    foreach ((array)($campos['bibliotecas'] ?? []) as $b) {
        $codigo = (int)($b['code'] ?? 0);
        if ($codigo <= 0) {
            continue;
        }
        $bibliotecas[] = [
            'id'         => $codigo,
            // El nombre de config.php manda (sirve para corregir los del catálogo).
            'nombre'     => BIBLIOTECAS[$codigo] ?? (trim((string)($b['name'] ?? '')) ?: ('Biblioteca ' . $codigo)),
            'inventario' => $b['value'] ?? null,
            // "open" es fijo por biblioteca: vale lo mismo en todos los libros y a cualquier hora.
            // 0 = biblioteca cerrada o fuera de servicio (no indica si el ejemplar está prestado).
            // config.php puede marcarla cerrada o abierta aunque el catálogo diga otra cosa.
            'abierta'    => abiertaSegunConfig($codigo, ($b['open'] ?? '1') !== '0'),
        ];
    }
    aprenderBibliotecas($bibliotecas);

    $isbns = [];
    foreach ((array)($campos['isbn'] ?? []) as $v) {
        $limpio = preg_replace('/[^0-9Xx]/', '', (string)$v);
        if (strlen($limpio) === 10 || strlen($limpio) === 13) {
            $isbns[] = strtoupper($limpio);
        }
    }

    $materias = array_values(array_filter(array_map(
        fn($m) => ($t = mb_strtolower(trim((string)$m))) === '' ? '' : mb_strtoupper(mb_substr($t, 0, 1)) . mb_substr($t, 1),
        (array)($campos['materia'] ?? [])
    )));

    $titulo = preg_split('/\s+:\s+/u', (string)($campos['título'] ?? ''), 2);

    $salida = [
        'mfn'         => $mfn,
        'titulo'      => trim($titulo[0]),
        'subtitulo'   => isset($titulo[1]) ? trim($titulo[1]) : null,
        'autor'       => autorLegible(preg_replace('/,\s*[\d\-? ]+$/', '', (string)($campos['autor principal'] ?? ''))),
        'edicion'     => $campos['edición'] ?? null,
        'imprenta'    => $campos['pie de imprenta'] ?? null,
        'editorial'   => editorialDe($campos['pie de imprenta'] ?? null),
        'paginas'     => $campos['descripción fisica'] ?? $campos['descripción física'] ?? null,
        'serie'       => $campos['serie'] ?? null,
        'isbn'        => $isbns[0] ?? null,
        'materias'    => $materias,
        'signatura'   => preg_replace('/\s+/', ' ', trim((string)($campos['signatura'] ?? ''))),
        'idioma'      => $campos['idioma'] ?? null,
        'bibliotecas' => $bibliotecas,
    ];

    guardarCache($clave, $salida);
    return $salida;
}

/** El catálogo responde JSON como text/html; a veces con BOM o espacios antes. */
function decodificar(string $raw): ?array
{
    $raw  = trim(preg_replace('/^\xEF\xBB\xBF/', '', $raw));
    $json = json_decode($raw, true);
    return is_array($json) ? $json : null;
}

function esFicha(?array $json): bool
{
    foreach ((array)$json as $item) {
        if (is_array($item) && in_array(mb_strtolower((string)($item['key'] ?? '')), ['bibliotecas', 'título', 'titulo'], true)) {
            return true;
        }
    }
    return false;
}

/**
 * Si la biblioteca está abierta: manda config.php ('cerrada' o 'abierta' con el motivo) y si no
 * dice nada, vale lo del catálogo ($catalogo puede ser null si todavía no se vio en ninguna ficha).
 */
function abiertaSegunConfig(int $id, ?bool $catalogo): ?bool
{
    $info = BIBLIOTECAS_INFO[$id] ?? [];
    if (!empty($info['cerrada'])) {
        return false;
    }
    if (!empty($info['abierta'])) {
        return true;
    }
    return $catalogo;
}

/** Nombres de bibliotecas aprendidos de las fichas ya vistas (código => nombre). */
function nombresBibliotecas(): array
{
    return leerCache('bibliotecas', PHP_INT_MAX) ?? [];
}

function aprenderBibliotecas(array $bibliotecas): void
{
    $mapa = nombresBibliotecas();
    $cambio = false;
    foreach ($bibliotecas as $b) {
        if (!isset($mapa[$b['id']]) && !str_starts_with($b['nombre'], 'Biblioteca ')) {
            $mapa[$b['id']] = $b['nombre'];
            $cambio = true;
        }
    }
    if ($cambio) {
        ksort($mapa);
        guardarCache('bibliotecas', $mapa);
    }

    // También recuerdo si cada biblioteca figura abierta, para el mapa.
    $estado = leerCache('bibliotecas_estado', PHP_INT_MAX) ?? [];
    $antes = $estado;
    foreach ($bibliotecas as $b) {
        $estado[$b['id']] = $b['abierta'];
    }
    if ($estado != $antes) {
        ksort($estado);
        guardarCache('bibliotecas_estado', $estado);
    }
}

/* ------------------------------------------------------- HTTP al catálogo */

function postCatalogo(string $body, string $accion = 'search.php'): string
{
    return http(CATALOGO_BASE . '/isis/opac/actions/' . $accion, [
        CURLOPT_POST       => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => [
            'Accept: application/json, text/javascript, */*; q=0.01',
            'Content-Type: application/x-www-form-urlencoded; charset=UTF-8',
            'X-Requested-With: XMLHttpRequest',
            'Origin: ' . CATALOGO_BASE,
            'Referer: ' . CATALOGO_BASE . '/',
        ],
    ]);
}

/** Abre la página de inicio para obtener una cookie de sesión (PHPSESSID) nueva. */
function renovarSesion(): void
{
    @unlink(COOKIE_JAR);
    http(CATALOGO_BASE . '/', []);
}

function http(string $url, array $opts): string
{
    $ch = curl_init($url);
    curl_setopt_array($ch, $opts + [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_USERAGENT      => USER_AGENT,
        CURLOPT_COOKIEJAR      => COOKIE_JAR,
        CURLOPT_COOKIEFILE     => COOKIE_JAR,
        CURLOPT_ENCODING       => '',
    ]);
    $res  = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err  = curl_error($ch);
    curl_close($ch);

    if ($res === false) {
        throw new RuntimeException("cURL: $err");
    }
    if ($code === 403) {
        throw new RuntimeException('403 de Cloudflare: probá desde otra IP o abrí el catálogo en un navegador desde esta máquina');
    }
    return (string)$res;
}

/* --------------------------------------------------------------- portadas */

/** Portada por ISBN si lo hay; si no, por título + autor. */
function portada(string $isbn, string $titulo, string $autor): ?string
{
    $clave = 'cover_' . md5(mb_strtolower("$isbn|$titulo|$autor"));
    $hit   = leerCache($clave, CACHE_TTL_PORTADA);
    // "Sin tapa" dura menos que una tapa encontrada: cada tanto vuelvo a probar.
    if ($hit !== null && $hit['url'] === null && leerCache($clave, CACHE_TTL_SIN_PORTADA) === null) {
        $hit = null;
    }
    if ($hit !== null) {
        return $hit['url'];
    }

    // Pruebo las fuentes en orden. Si alguna falla (cupo agotado, caída, timeout) sigo con la
    // siguiente, pero un "no hay tapa" solo se guarda si todas respondieron bien: un error no
    // es lo mismo que un libro sin tapa.
    $fuentes = [];
    if ($isbn !== '') {
        $fuentes[] = fn() => portadaOpenLibraryIsbn($isbn);
        $fuentes[] = fn() => portadaGoogleBooks('isbn:' . $isbn);
    }
    if ($titulo !== '') {
        $fuentes[] = fn() => portadaOpenLibrary($titulo, $autor);
        $fuentes[] = fn() => portadaGoogleBooks('intitle:' . $titulo . ($autor !== '' ? ' inauthor:' . $autor : ''));
    }
    $url = null;
    $fallo = false;
    foreach ($fuentes as $fuente) {
        try {
            if ($url = $fuente()) {
                break;
            }
        } catch (RuntimeException $e) {
            $fallo = true;
            error_log('Portada: ' . $e->getMessage());
        }
    }
    if ($url !== null || !$fallo) {
        guardarCache($clave, ['url' => $url]);
    }
    return $url;
}

function portadaOpenLibraryIsbn(string $isbn): ?string
{
    // ?default=false hace que Open Library devuelva 404 si no tiene la tapa.
    $ol = "https://covers.openlibrary.org/b/isbn/$isbn-M.jpg?default=false";
    $ch = curl_init($ol);
    curl_setopt_array($ch, [CURLOPT_NOBODY => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 10, CURLOPT_USERAGENT => USER_AGENT]);
    curl_exec($ch);
    $codigo = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($codigo === 200) {
        return str_replace('?default=false', '', $ol);
    }
    if ($codigo === 404) {
        return null;
    }
    throw new RuntimeException("Open Library (ISBN $isbn) respondió $codigo");
}

function portadaOpenLibrary(string $titulo, string $autor): ?string
{
    $q = http_build_query(array_filter([
        'title'  => $titulo,
        'author' => $autor,
        'fields' => 'cover_i',
        'limit'  => 5,
    ]));
    $json = json_decode(httpExterno("https://openlibrary.org/search.json?$q"), true);
    if (!is_array($json)) {
        throw new RuntimeException('Open Library respondió algo que no es JSON');
    }
    foreach ($json['docs'] ?? [] as $doc) {
        if (!empty($doc['cover_i'])) {
            return 'https://covers.openlibrary.org/b/id/' . (int)$doc['cover_i'] . '-M.jpg';
        }
    }
    return null;
}

function portadaGoogleBooks(string $q): ?string
{
    $json = json_decode(httpExterno('https://www.googleapis.com/books/v1/volumes?maxResults=5&q=' . urlencode($q)), true);
    if (!is_array($json)) {
        throw new RuntimeException('Google Books respondió algo que no es JSON');
    }
    foreach ($json['items'] ?? [] as $it) {
        $img = $it['volumeInfo']['imageLinks']['thumbnail'] ?? null;
        if ($img) {
            return str_replace('http://', 'https://', $img);
        }
    }
    return null;
}

function httpExterno(string $url): string
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_USERAGENT      => USER_AGENT,
    ]);
    $res    = curl_exec($ch);
    $codigo = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error  = curl_error($ch);
    curl_close($ch);
    // Un error (429 por cupo, 5xx, timeout) se avisa con una excepción para no confundirlo
    // con "no encontré nada".
    if ($res === false) {
        throw new RuntimeException("$url: $error");
    }
    if ($codigo !== 200) {
        throw new RuntimeException("$url respondió $codigo");
    }
    return (string)$res;
}

/* ------------------------------------------------------------------ caché */

function leerCache(string $clave, int $ttl): ?array
{
    $f = CACHE_DIR . "/$clave.json";
    if (is_file($f) && filemtime($f) > time() - $ttl) {
        return json_decode((string)file_get_contents($f), true);
    }
    return null;
}

function guardarCache(string $clave, array $datos): void
{
    file_put_contents(CACHE_DIR . "/$clave.json", json_encode($datos, JSON_UNESCAPED_UNICODE), LOCK_EX);
}

function responder(array $datos, int $codigo = 200): never
{
    http_response_code($codigo);
    echo json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

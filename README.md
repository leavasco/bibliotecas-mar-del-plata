# Bibliotecas de Mar del Plata

Frontend amigable para el catálogo de las bibliotecas municipales de Mar del Plata.

## Archivos

- `index.html`: la página (buscador, grilla de tapas, ficha con bibliotecas y signatura).
- `api.php`: puente al catálogo. Hace el mismo POST que la página oficial a
  `/isis/opac/actions/search.php` (`filter=all&equation=...`), normaliza el JSON y busca portadas.
- `config.php`: URL base, tiempos de caché y el mapa de números de biblioteca a nombres.
- `cache/`: se crea solo; guarda búsquedas (6 h), portadas (30 días; "sin tapa" 7 días) y la cookie de sesión.
  Si una fuente de tapas falla (por ejemplo Google Books con el cupo agotado, error 429), el
  resultado no se guarda y se vuelve a intentar en la próxima visita.

## Instalación

1. Copiar la carpeta a un servidor con PHP 8.1+ y la extensión cURL.
2. Darle permiso de escritura a la carpeta (para `cache/`).
3. Abrir `index.html` desde ese servidor.

Conviene que sea una máquina con IP de Argentina: el catálogo está detrás de Cloudflare,
que suele bloquear IPs de servidores en la nube. Si `api.php` responde 502 y en el log aparece
"403 de Cloudflare", ese es el motivo.

La sesión (`PHPSESSID`) se pide sola abriendo la página de inicio cuando la búsqueda no devuelve JSON.
No hace falta copiar cookies del navegador.

## Cómo usa el catálogo

- Búsqueda: `POST /isis/opac/actions/search.php` con `filter=...&equation=...`. Valores de
  `filter`: all, autor, titulo, materia, coleccion, isbn, idioma, invent.
- Ficha: `POST /isis/opac/actions/searchMFN.php` con `MFN=...` (en mayúsculas: con `mfn` el
  catálogo falla con `Undefined array key "MFN"`). Trae ISBN, materias, serie, páginas y las
  bibliotecas con nombre.
- Después de cada búsqueda la página pide las fichas de a 3 por vez (con caché de 7 días)
  para armar las etiquetas por materia y buscar la tapa por ISBN.
- Los nombres de bibliotecas se aprenden de cada ficha y quedan en `cache/bibliotecas.json`.
  Se pueden fijar o corregir en `BIBLIOTECAS` dentro de `config.php`.

## Bibliotecas cerradas (`"open"`)

La ficha trae `"open":"1"` o `"0"` por biblioteca. Al comparar 116 fichas (18/12/2026, 21:40 h),
cada biblioteca tuvo siempre el mismo valor en todos los libros, y a esa hora casi todas
figuraban con 1. Por eso no indica ni si el ejemplar está prestado ni el horario: indica que la
biblioteca está cerrada o fuera de servicio. Con 0 figuraban: villa victoria (18),
Escritores Marplatenses (19), Alfonsina Storni (89 y 92), Herman Figlas (90), Angel Senger (98),
Gral. San Martin (100) y Juan Carlos Castagnino (102).

Además, `config.php` puede marcar una biblioteca cerrada aunque el catálogo diga que está abierta
(campo `cerrada` en `BIBLIOTECAS_INFO`, con el motivo). Así está Alicia Moreau de Justo (101):
se jubiló su bibliotecaria (dato de un vecino, 12/2026).

Al revés, el campo `abierta` (también con el motivo) la marca abierta aunque el catálogo diga 0.
Así está Escritores Marplatenses (19): es la Biblioteca de Autores Marplatenses, una sección en el
primer piso de la Marechal que sigue con actividades (2026). Sus libros llevan signatura "MDP …".
Esto también se aplica a las fichas ya guardadas en `cache/`.

`api.php` lo devuelve como `abierta` (true/false). La página cuenta solo las abiertas en cada
tarjeta y muestra las cerradas aparte en la ficha.

## Dónde quedan

`BIBLIOTECAS_INFO` en `config.php` guarda dirección, barrio y teléfono de cada biblioteca;
`api.php?action=bibliotecas` lo devuelve y la ficha muestra "Dónde quedan", donde la dirección
es un enlace a Google Maps (solo para las bibliotecas abiertas; si no hay dirección cargada,
aparece "Buscar en Google Maps", que busca la biblioteca por nombre). Las direcciones que vienen
solo de un listado viejo de terceros están marcadas `confirmada: false` y la página las muestra
"a confirmar". Falta saber cuál Alfonsina Storni es la 89 y cuál la 92.

El censo de la Biblioteca Nacional tiene 20 de estas bibliotecas, con nombre completo, contacto y
coordenadas. Su mapa las carga de
`https://www.bn.gov.ar/mapa-censo/show.php?provincia=Todas&localidad=Mar%20del%20Plata&nombre=&tipo=Todas`
(JSON con `bid`, `nombre`, `direccion`, `x` = latitud, `y` = longitud); la ficha de cada una está en
`https://www.bn.gov.ar/mapa-censo/biblioteca/BIPU<bid>/`.

Mientras no hay búsqueda, la portada muestra un mapa (Leaflet, con el mapa base Esri World Street Map). Al buscar se
oculta y aparece el enlace "Ver mapa de bibliotecas", que abre el mismo mapa en una ventana,
con todas las que tienen `lat`/`lng`. Las coordenadas salen del censo de la Biblioteca Nacional,
de OpenStreetMap y de Nominatim (12/2026). Con `aprox: true` solo se ubicó la calle o el barrio, y el mapa las dibuja con un
punto hueco. Si te confirman una dirección, corregí `lat`/`lng` y sacá `aprox`.
`cache/bibliotecas_estado.json` guarda cuáles están abiertas (se actualiza con cada ficha).

## Pendiente

- **Disponibilidad del ejemplar** (prestado o en estante): el catálogo no la expone en la ficha.

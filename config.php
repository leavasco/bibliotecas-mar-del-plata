<?php
declare(strict_types=1);

const CATALOGO_BASE = 'https://catalogodelibros.mardelplata.gov.ar';
const USER_AGENT    = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';

const CACHE_DIR  = __DIR__ . '/cache';
const COOKIE_JAR = CACHE_DIR . '/cookies.txt';

const CACHE_TTL_BUSQUEDA = 6 * 3600;        // 6 horas
const CACHE_TTL_PORTADA  = 30 * 24 * 3600;  // 30 días
const CACHE_TTL_SIN_PORTADA = 7 * 24 * 3600; // 7 días: "no hay tapa" se vuelve a probar antes
const CACHE_TTL_FICHA    = 7 * 24 * 3600;   // 7 días

// Valores del campo "filter" del catálogo (desplegable "Buscar en"), todos confirmados en DevTools.
// invent = número de inventario: la API lo acepta pero la página no lo ofrece.
const FILTROS_PERMITIDOS = ['all', 'autor', 'titulo', 'materia', 'coleccion', 'isbn', 'idioma', 'invent'];

/**
 * Número de biblioteca => nombre. Opcional: api.php aprende los nombres solo
 * de cada ficha que abre (cache/bibliotecas.json). Esto sirve para fijar
 * nombres de antemano o corregirlos. El -1 del catálogo es un marcador.
 */
const BIBLIOTECAS = [
    // Nombres completos del censo de la Biblioteca Nacional (bn.gov.ar/mapa-censo, 12/2026), salvo aclaración.
    1   => 'Pública Municipal Leopoldo Lugones',
    2   => 'Pública Municipal Nicolás Avellaneda',
    3   => 'Pública Municipal Sierra de los Padres',
    4   => 'Pública Municipal Jorge Newbery',
    5   => 'Pública Municipal 9 de Julio',
    6   => 'Pública Batán',   // así la nombra Cultura Mar del Plata (folleto de EUDEM, 2026)
    7   => 'Pública Municipal Mariano Moreno',
    8   => 'Pública Municipal Laguna de los Padres',
    12  => 'Pública Municipal Leopoldo Marechal',
    13  => 'Municipal Especial Parlante para Ciegos',
    14  => 'Depositaria de las Naciones Unidas y Hábitat',
    17  => 'Municipal Especializada en Teatro Armando Chulak',   // libraries.org (2024)
    18  => 'Villa Victoria',
    19  => 'de Autores Marplatenses',   // en el catálogo, "Escritores Marplatenses" (sección de la Marechal)
    87  => 'Pública Protegida Rino de Toffoli',
    // Hay dos sedes con el mismo nombre (Acevedo 7595, Aeroparque, y Martínez 4570, Parque
    // Camet) pero no sé qué número es cada una. Cuando se sepa, poner el barrio en vez del número.
    89  => 'Alfonsina Storni (sede 89)',
    90  => 'Pública Protegida Herman Figlas (Bichito de Luz)',   // listado municipal con coordenadas (12/2026)
    91  => 'Pública Protegida Alonso Crespo',
    92  => 'Alfonsina Storni (sede 92)',
    94  => 'Pública Protegida Almafuerte',
    95  => 'Pública Municipal Manuel Belgrano',
    96  => 'Pública Protegida Playa Serena',
    97  => 'Pública Protegida Roberto Arlt',
    98  => 'Pública Protegida Angel Senger',   // listado municipal
    99  => 'Pública Protegida Ricardo Rojas',
    100 => 'Pública Protegida General San Martín',   // listado municipal
    101 => 'Pública Protegida Alicia Moreau de Justo',   // listado municipal
    102 => 'Pública Protegida Juan Carlos Castagnino',
    103 => 'Pública Protegida Estación Chapadmalal',
];

/**
 * Dónde queda cada biblioteca (número del catálogo => datos). La página arma con esto
 * la sección "Dónde quedan" y el enlace a Google Maps.
 *  - confirmada: true  = sitio de turismo municipal o censo de la Biblioteca Nacional (2026).
 *  - confirmada: false = solo en un listado viejo de terceros (magicsc.com); mostrar "a confirmar".
 *  - web, email: sitio o red social, y correo de la biblioteca (opcionales).
 *  - whatsapp: número de WhatsApp cuando es distinto del teléfono. Si es el mismo, alcanza con
 *    poner "(WhatsApp)" al final de 'tel'.
 *  - horario: días y horas de atención, como texto (opcional).
 *  - cerrada: motivo, para marcarla cerrada aunque el catálogo la figure abierta.
 *  - abierta: motivo, para marcarla abierta aunque el catálogo la figure cerrada ("open":"0").
 *  - localidad: para las que no están en la ciudad de Mar del Plata.
 *  - lat/lng: para el mapa. Las 20 del censo usan sus coordenadas (bn.gov.ar/mapa-censo/show.php,
 *    12/2026), salvo las que ya estaban ubicadas exactas a menos de 150 m (OpenStreetMap/Nominatim)
 *    y la 91 (Google Maps). aprox = solo se ubicó la calle o el barrio, no el número.
 * Faltan las dos Alfonsina Storni (89 y 92):
 * hay dos sedes (Acevedo 7595, Aeroparque, y Martínez 4570, Parque Camet) pero no sé qué
 * número es cada una.
 */
const BIBLIOTECAS_INFO = [
    1   => ['direccion' => 'Ayolas 3813', 'barrio' => 'Villa Lourdes (Puerto)', 'tel' => '(0223) 489-1260', 'web' => 'https://www.facebook.com/187355031840120', 'confirmada' => true, 'lat' => -38.040715, 'lng' => -57.552484],
    2   => ['direccion' => 'Joaquín V. González 1918', 'barrio' => 'Caisamar', 'tel' => '(0223) 471-1309', 'whatsapp' => '223 696-9659', 'email' => 'biblioavellaneda@gmail.com', 'web' => 'https://www.instagram.com/amigos_biblio_avellaneda/', 'confirmada' => true, 'lat' => -37.951576, 'lng' => -57.560109],
    3   => ['direccion' => 'Padre Luis Varetto 251', 'localidad' => 'Sierra de los Padres', 'email' => 'bibliotecapulicasierras@outlook.com', 'web' => 'https://www.facebook.com/100010682139647', 'confirmada' => true, 'lat' => -37.9155979, 'lng' => -57.7442923],
    4   => ['direccion' => 'Paraguay 2280', 'barrio' => 'Jorge Newbery', 'tel' => '(0223) 487-5999', 'email' => 'bib.newbery@mardelplata.gov.ar', 'confirmada' => true, 'lat' => -37.9727134, 'lng' => -57.6127442],
    5   => ['direccion' => 'Estado de Israel 1100', 'barrio' => 'Villa 9 de Julio', 'tel' => '(0223) 499-6364', 'email' => 'biblioteca9dejuliomgp@gmail.com', 'web' => 'https://www.facebook.com/bibliotecamunicipal9dejuliomdp', 'confirmada' => true, 'lat' => -37.972202, 'lng' => -57.586951],
    6   => ['direccion' => 'Calle 136 entre 153 y 155', 'localidad' => 'Batán', 'tel' => '(0223) 464-1483', 'confirmada' => true, 'lat' => -38.0069375, 'lng' => -57.7103125],
    7   => ['direccion' => 'Marconi 2000', 'barrio' => 'Don Bosco', 'tel' => '(0223) 499-6309', 'email' => 'bibliomarianomoreno30@gmail.com', 'confirmada' => true, 'lat' => -37.988477, 'lng' => -57.574914],
    8   => ['direccion' => 'Predio lindero a la Reducción del Pilar', 'localidad' => 'Laguna de los Padres', 'tel' => '(0223) 469-4022', 'confirmada' => true, 'lat' => -37.939868, 'lng' => -57.7198991],
    9   => ['direccion' => 'Av. Libertad 5265', 'barrio' => 'Villa Primera', 'confirmada' => true, 'lat' => -37.9800625, 'lng' => -57.5690625],
    12  => ['direccion' => '25 de Mayo 3108', 'barrio' => 'Centro', 'tel' => '(0223) 499-7878', 'whatsapp' => '223 542-3677', 'email' => 'bib.marechal@mardelplata.gov.ar', 'confirmada' => true, 'lat' => -37.99548, 'lng' => -57.551032],
    13  => ['direccion' => 'Alte. Brown 3600', 'barrio' => 'Plaza Peralta Ramos', 'tel' => '(0223) 491-5951', 'email' => 'bibliotecaparlantemdp@gmail.com', 'web' => 'https://www.facebook.com/biblioteca.parlante', 'confirmada' => true, 'lat' => -37.998619, 'lng' => -57.561926],
    14  => ['direccion' => 'Olavarría 2508', 'barrio' => 'Estación Terminal', 'tel' => '(0223) 451-5795', 'email' => 'bib.nacionesunidas@mardelplata.gov.ar', 'web' => 'https://www.instagram.com/bib.nacionesunidas/', 'confirmada' => true, 'lat' => -38.0121214, 'lng' => -57.5400389],
    16  => ['direccion' => '25 de Mayo 3172 (en la Fundación Papelnonos)', 'barrio' => 'Centro', 'confirmada' => true, 'lat' => -37.9949375, 'lng' => -57.5511875],
    17  => ['direccion' => 'Olavarría 2508', 'barrio' => 'Estación Terminal', 'tel' => '(0223) 451-9621', 'email' => 'bibliotecamunicipalchulak@gmail.com', 'web' => 'https://www.facebook.com/bibliotecamunicipalchulak', 'confirmada' => true, 'lat' => -38.0121875, 'lng' => -57.5400625],
    18  => ['direccion' => 'Matheu 1851 (Centro Cultural Victoria Ocampo)', 'barrio' => 'Divino Rostro', 'tel' => '(0223) 455-6518', 'whatsapp' => '223 634-9800', 'email' => 'educacion.ccvo@mardelplata.gov.ar', 'confirmada' => true, 'lat' => -38.0197027, 'lng' => -57.5527574],
    19  => ['direccion' => '25 de Mayo 3108, primer piso (en la Biblioteca Leopoldo Marechal)', 'barrio' => 'Centro', 'abierta' => 'Es una sección de la Marechal y tiene actividades (club de lectura, 2026); el catálogo la marca "open":"0"', 'confirmada' => true, 'lat' => -37.99548, 'lng' => -57.551032],
    87  => ['direccion' => 'Tripulantes del Fournier 5450', 'barrio' => 'El Progreso', 'email' => 'bibliotecatoffoli@gmail.com', 'confirmada' => true, 'lat' => -38.036831, 'lng' => -57.575273],
    88  => ['direccion' => 'Los Eucaliptos 642', 'barrio' => 'Bosque Alegre', 'tel' => '(0223) 419-2027', 'whatsapp' => '223 346-3190', 'email' => 'bibliogladyssmith@gmail.com', 'web' => 'https://www.instagram.com/bibliobosquealegre/', 'confirmada' => true, 'lat' => -38.00795567, 'lng' => -57.59000439],
    90  => ['direccion' => 'Dellepiane 2431', 'barrio' => 'Florencio Sánchez', 'confirmada' => true, 'lat' => -38.03913319, 'lng' => -57.58694939],
    91  => ['direccion' => 'Nápoles 6825', 'barrio' => 'El Martillo', 'horario' => 'Lunes a viernes de 9 a 16 h', 'tel' => '223 601-1862', 'email' => 'bib.crespo@mardelplata.gov.ar', 'web' => 'https://www.instagram.com/bibliotecaalonsocrespo/', 'confirmada' => true, 'lat' => -38.0324378, 'lng' => -57.5930816],
    94  => ['direccion' => 'Primera Junta 6521', 'barrio' => 'Almafuerte', 'tel' => '(0223) 470-1115', 'email' => 'bib.almafuerte@mardelplata.gov.ar', 'confirmada' => true, 'lat' => -37.99372, 'lng' => -57.597974],
    95  => ['direccion' => 'Yapeyú 1463', 'barrio' => 'General Belgrano', 'tel' => '(0223) 465-1357', 'email' => 'bibliotecambelgrano@gmail.com', 'confirmada' => true, 'lat' => -37.9975217, 'lng' => -57.6244665],
    96  => ['direccion' => 'Calle 445 N° 350', 'barrio' => 'Playa Serena', 'email' => 'bibliotecaplayaserena@gmail.com', 'web' => 'https://www.instagram.com/bibliotecaplayaserena/', 'confirmada' => true, 'lat' => -38.1056476, 'lng' => -57.58211],
    97  => ['direccion' => 'La Salle 545', 'barrio' => 'Los Pinares', 'tel' => '(0223) 477-4250', 'email' => 'arltbiblioteca@gmail.com', 'web' => 'https://www.facebook.com/profile.php?id=301433917420698', 'confirmada' => true, 'lat' => -37.95913, 'lng' => -57.576424],
    98  => ['direccion' => 'Marcelo T. de Alvear 2640', 'barrio' => 'Cerrito Sur', 'confirmada' => true, 'lat' => -38.04977581, 'lng' => -57.57616581],
    99  => ['direccion' => 'Galicia 2428', 'barrio' => 'Gral. San Martín', 'email' => 'bib.rojas@mardelplata.gov.ar', 'confirmada' => true, 'lat' => -38.043674, 'lng' => -57.580595],
    100 => ['direccion' => 'Luzuriaga y López de Gomara', 'barrio' => 'López de Gomara', 'confirmada' => true, 'lat' => -37.95240745, 'lng' => -57.58394459],
    101 => ['direccion' => 'Comandante Luis Piedrabuena 6800', 'barrio' => 'Jardín de Peralta Ramos', 'tel' => '(0223) 467-3146', 'cerrada' => 'Se jubiló su bibliotecaria (dato de un vecino, 12/2026)', 'confirmada' => true, 'lat' => -38.06680086, 'lng' => -57.56216278],
    102 => ['direccion' => 'Pedro Camet 1125', 'barrio' => 'Estación Camet', 'email' => 'bib.castagnino@mardelplata.gov.ar', 'confirmada' => true, 'lat' => -37.8920309, 'lng' => -57.6018358],
    103 => ['direccion' => 'Av. F entre calles 7 y 9', 'localidad' => 'Estación Chapadmalal', 'tel' => '(0223) 464-0557', 'email' => 'bib.chapadmalal@mardelplata.gov.ar', 'confirmada' => true, 'lat' => -38.0369305, 'lng' => -57.7131328],
];

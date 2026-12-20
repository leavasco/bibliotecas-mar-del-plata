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
    5  => '9 de Julio',
    18 => 'Villa Victoria',
    // Hay dos sedes con el mismo nombre (Acevedo 7595, Aeroparque, y Martínez 4570, Parque
    // Camet) pero no sé qué número es cada una. Cuando se sepa, poner el barrio en vez del número.
    89 => 'Alfonsina Storni (sede 89)',
    92 => 'Alfonsina Storni (sede 92)',
    94 => 'Pública Protegida Almafuerte',   // nombre completo según el censo de la Biblioteca Nacional (BIPU064)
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
 *  - lat/lng: para el mapa (OpenStreetMap/Nominatim, 12/2026). aprox = solo se ubicó la calle
 *    o el barrio, no el número. 102 (Castagnino, Estación Camet) no se pudo ubicar.
 * Faltan: 3 Sierra de los Padres, 18 Villa Victoria, y las dos Alfonsina Storni (89 y 92):
 * hay dos sedes (Acevedo 7595, Aeroparque, y Martínez 4570, Parque Camet) pero no sé qué
 * número es cada una.
 */
const BIBLIOTECAS_INFO = [
    1   => ['direccion' => 'Ayolas 3813', 'barrio' => 'Villa Lourdes (Puerto)', 'tel' => '(0223) 489-1260', 'confirmada' => true, 'lat' => -38.040715, 'lng' => -57.552484],
    2   => ['direccion' => 'Joaquín V. González 1918', 'barrio' => 'Caisamar', 'tel' => '(0223) 471-1309', 'whatsapp' => '223 696-9659', 'email' => 'biblioavellaneda@gmail.com', 'web' => 'https://www.instagram.com/amigos_biblio_avellaneda/', 'confirmada' => true, 'lat' => -37.951576, 'lng' => -57.560109],
    4   => ['direccion' => 'Paraguay 2280', 'barrio' => 'Jorge Newbery', 'tel' => '(0223) 487-5999', 'confirmada' => true, 'lat' => -37.960611, 'lng' => -57.603265, 'aprox' => true],
    5   => ['direccion' => 'Estado de Israel 1100', 'barrio' => 'Villa 9 de Julio', 'tel' => '(0223) 499-6364', 'confirmada' => true, 'lat' => -37.972202, 'lng' => -57.586951],
    6   => ['direccion' => 'Calle 136 entre 153 y 155', 'localidad' => 'Batán', 'tel' => '(0223) 464-1483', 'confirmada' => false, 'lat' => -38.007974, 'lng' => -57.710442, 'aprox' => true],
    7   => ['direccion' => 'Marconi 2000', 'barrio' => 'Don Bosco', 'tel' => '(0223) 499-6309', 'confirmada' => true, 'lat' => -37.988477, 'lng' => -57.574914],
    8   => ['direccion' => 'Junto a la Reducción del Pilar', 'localidad' => 'Laguna de los Padres', 'tel' => '(0223) 469-4022', 'confirmada' => false, 'lat' => -37.941147, 'lng' => -57.727371, 'aprox' => true],
    9   => ['direccion' => 'Av. Libertad 5275', 'barrio' => 'Villa Primera', 'confirmada' => false, 'lat' => -37.97231, 'lng' => -57.58473, 'aprox' => true],
    12  => ['direccion' => '25 de Mayo 3108', 'barrio' => 'Centro', 'tel' => '223 542-3677 (WhatsApp)', 'confirmada' => true, 'lat' => -37.99548, 'lng' => -57.551032],
    13  => ['direccion' => 'Alte. Brown 3600', 'barrio' => 'Plaza Peralta Ramos', 'tel' => '(0223) 491-5951', 'confirmada' => true, 'lat' => -37.998619, 'lng' => -57.561926],
    16  => ['direccion' => '25 de Mayo 3172 (Biblioteca de Música)', 'barrio' => 'Centro', 'confirmada' => false, 'lat' => -37.995012, 'lng' => -57.551344],
    19  => ['direccion' => '9 de Julio 3276 (La Casa del Movimiento)', 'barrio' => 'Centro', 'confirmada' => false, 'lat' => -37.99358, 'lng' => -57.551765],
    87  => ['direccion' => 'Tripulantes del Fournier 5450', 'barrio' => 'El Progreso', 'confirmada' => false, 'lat' => -38.036831, 'lng' => -57.575273],
    88  => ['direccion' => 'Los Eucaliptos 642', 'barrio' => 'Bosque Alegre', 'tel' => '223 346-3190 (WhatsApp)', 'web' => 'https://www.instagram.com/bibliobosquealegre/', 'confirmada' => true, 'lat' => -38.005771, 'lng' => -57.590754],
    90  => ['direccion' => 'Dellepiane 2431', 'barrio' => 'Florencio Sánchez', 'confirmada' => false, 'lat' => -38.03895, 'lng' => -57.586959],
    91  => ['direccion' => 'Nápoles 6825', 'barrio' => 'El Martillo', 'confirmada' => false, 'lat' => -38.03236, 'lng' => -57.593099],
    94  => ['direccion' => 'Primera Junta 6521', 'barrio' => 'Almafuerte', 'tel' => '(0223) 470-1115', 'email' => 'bib.almafuerte@mardelplata.gov.ar', 'confirmada' => true, 'lat' => -37.99372, 'lng' => -57.597974],
    95  => ['direccion' => 'Yapeyú 1463', 'barrio' => 'General Belgrano', 'tel' => '(0223) 465-1357', 'confirmada' => true, 'lat' => -37.997462, 'lng' => -57.625237, 'aprox' => true],
    96  => ['direccion' => 'Calle 11 N° 350', 'barrio' => 'Playa Serena', 'confirmada' => false, 'lat' => -38.103243, 'lng' => -57.584218, 'aprox' => true],
    97  => ['direccion' => 'La Salle 545', 'barrio' => 'Los Pinares', 'confirmada' => true, 'lat' => -37.95913, 'lng' => -57.576424],
    98  => ['direccion' => 'Marcelo T. de Alvear 2640', 'barrio' => 'Cerrito Sur', 'confirmada' => false, 'lat' => -38.048515, 'lng' => -57.576786, 'aprox' => true],
    99  => ['direccion' => 'Galicia 2428', 'barrio' => 'Gral. San Martín', 'confirmada' => false, 'lat' => -38.043674, 'lng' => -57.580595],
    100 => ['direccion' => 'Brigadier Emilio Gómez y López de Gomara', 'barrio' => 'López de Gomara', 'confirmada' => false, 'lat' => -37.959118, 'lng' => -57.582992, 'aprox' => true],
    101 => ['direccion' => 'La Golondrina 136', 'barrio' => 'Jardín de Peralta Ramos', 'cerrada' => 'Se jubiló su bibliotecaria (dato de un vecino, 12/2026)', 'confirmada' => false, 'lat' => -38.068385, 'lng' => -57.566025, 'aprox' => true],
    102 => ['direccion' => 'Pedro Camet 1125', 'barrio' => 'Estación Camet', 'confirmada' => false],
    103 => ['direccion' => 'Av. F y calle 7', 'barrio' => 'Estación Chapadmalal', 'confirmada' => false, 'lat' => -38.03694, 'lng' => -57.71174, 'aprox' => true],
];

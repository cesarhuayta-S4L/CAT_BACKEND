<?php
// Datos mensuales de la vista "Histórico" (mismos indicadores que el Resumen gráfico).
// GET ?pais=MEXICO | PERU,MEXICO | TODOS &archivo=HISTORICO (por defecto) | CMU | REAL_MES | BUDGET | REBUDGET | FORECAST
// HISTORICO = el real: meses cerrados del CMU y, donde no hay CMU, el REAL_MES.
require_once __DIR__ . '/lib/auth.php';
require_auth();
require_once __DIR__ . '/config/conexion.php';
require_once __DIR__ . '/lib/respuesta.php';
require_once __DIR__ . '/lib/cac.php';
require_once __DIR__ . '/lib/indicadores.php';
require_once __DIR__ . '/lib/resumen_anual.php';
require_once __DIR__ . '/lib/historico.php';

$pais = strtoupper(param('pais', 'PERU'));
$permitidos = explode(',', PAISES_RESUMEN_ANUAL);
$paises = ($pais === 'TODOS') ? $permitidos : array_values(array_intersect($permitidos, array_map('trim', explode(',', $pais))));
if (count($paises) === 0) responderError('País inválido');

$archivo = strtoupper(param('archivo', 'HISTORICO'));
if (!in_array($archivo, array('HISTORICO', 'CMU', 'BUDGET', 'REBUDGET', 'FORECAST', 'REAL_MES'))) responderError('Escenario inválido');

$corte = date('Y-m-d', strtotime('-1 day'));   // hasta ayer
$anio  = (int)substr($corte, 0, 4);

$datos = obtenerMensualPorPais($paises, $anio, $corte);
if ($datos === false) responderError('Error al consultar', 500);

$series = array();
for ($a = PRIMER_ANIO_RESUMEN; $a <= $anio; $a++) {
    $series[(string)$a] = serieMensualAnio($datos, $paises, $archivo, $a, $corte);
}

responder(array(
    'pais'    => $pais,
    'archivo' => $archivo,
    'anio'    => $anio,
    'corte'   => $corte,
    'series'  => (object)$series,
));

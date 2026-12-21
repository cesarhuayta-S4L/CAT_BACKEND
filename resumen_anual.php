<?php
// Datos anuales de la vista "Resumen gráfico".
// GET ?pais=MEXICO | PERU,MEXICO | TODOS
require_once __DIR__ . '/lib/auth.php';
require_auth();
require_once __DIR__ . '/config/conexion.php';
require_once __DIR__ . '/lib/respuesta.php';
require_once __DIR__ . '/lib/cac.php';
require_once __DIR__ . '/lib/indicadores.php';
require_once __DIR__ . '/lib/resumen_anual.php';

$pais = strtoupper(param('pais', 'MEXICO'));
$permitidos = explode(',', PAISES_RESUMEN_ANUAL);
// TODOS = solo los países del portal (REAL_MES trae además islas, hubs, etc.)
$paises = ($pais === 'TODOS') ? $permitidos : array_values(array_intersect($permitidos, array_map('trim', explode(',', $pais))));
if (count($paises) === 0) responderError('País inválido');

$corte = date('Y-m-d', strtotime('-1 day'));   // hasta ayer
$anio  = (int)substr($corte, 0, 4);

$datos = obtenerMensualPorPais($paises, $anio, $corte);
if ($datos === false) responderError('Error al consultar', 500);

$series = array();
foreach (seriesResumenAnual($anio) as $s) {
    $series[] = array('id' => $s['id'], 'tipo' => $s['tipo'], 'anio' => $s['anio'])
              + calcularSerieAnual($datos, $paises, $s['archivo'], $s['anio'], $corte);
}

responder(array(
    'pais'   => $pais,
    'anio'   => $anio,
    'corte'  => $corte,
    'series' => $series,
));

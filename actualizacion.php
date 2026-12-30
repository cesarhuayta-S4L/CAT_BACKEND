<?php
// Fecha de actualización del REAL por indicador: último día con dato cargado en REAL_MES.
// GET ?pais=MEXICO | PERU,MEXICO | TODOS
// Respuesta: { pais, fecha_general, indicadores: { leads: { fecha, paises: { MEXICO: '2026-11-30', ... } }, ... } }
require_once __DIR__ . '/lib/auth.php';
require_auth();
require_once __DIR__ . '/config/conexion.php';
require_once __DIR__ . '/lib/respuesta.php';
require_once __DIR__ . '/lib/cac.php';

$pais = param('pais', 'PERU');

// Cada indicador depende de uno o más grupos de conceptos. Dentro de un grupo vale cualquiera
// (alternativas); entre grupos manda el más atrasado, porque el indicador solo está completo hasta ahí.
$leads     = array('LEADS');
$inversion = array('INVERSION (MILLONES)', 'CPL CON IVA');
$matric    = array('MATRICULAS');
$agentes   = array('AGENTES INICIO TOTAL', 'AGENTES FINAL TOTAL');
$mkt       = array('MARKETING COST', 'INVERSION (MILLONES)', 'REMUNERACIONES MAC', 'BRANDING', 'TELEFONO MAC', 'OTROS GASTOS MAC', 'TELEFONIA MAC');
$ventas    = array('SALES COST', 'COSTO DE PERSONAL', 'REMUNERACIONES SOPORTE', 'TERCEROS', 'OTROS GASTOS SAC', 'BOLSA MILLONARIA', 'COSTO DE TELEFONO POR LEAD', 'TELEFONO');

$MAPA = array(
    'leads'          => array($leads),
    'cpl'            => array($leads, $inversion),
    'inversion'      => array($inversion),
    'brutas'         => array($matric),
    'netas'          => array($matric),
    'cr'             => array($leads, $matric),
    'agentes'        => array($agentes),
    'vpa'            => array($matric, $agentes),
    'lpa'            => array($leads, $agentes),
    'marketing_cost' => array($mkt),
    'sales_cost'     => array($ventas),
    'mac'            => array($mkt, $matric),
    'sac'            => array($ventas, $matric),
    'cac_bruto'      => array($mkt, $ventas, $matric),
    'cac_neto'       => array($mkt, $ventas, $matric),
    'sac_mas_mac'    => array($mkt, $ventas),
    'tp'             => array(array('TP'), $matric),
    'fmp'            => array(array('FMP'), $matric),
);

$fechas = obtenerUltimasFechasReal($pais);
if ($fechas === false) responderError('No se pudo consultar la fecha de actualización', 500);

// Fecha de un indicador para un país: el mínimo entre grupos del máximo dentro de cada grupo.
function fechaIndicador($conceptosPais, $grupos) {
    $resultado = null;
    foreach ($grupos as $grupo) {
        $maxGrupo = null;
        foreach ($grupo as $c) {
            if (isset($conceptosPais[$c]) && ($maxGrupo === null || $conceptosPais[$c] > $maxGrupo)) $maxGrupo = $conceptosPais[$c];
        }
        if ($maxGrupo === null) return null; // falta un componente: el indicador no tiene real
        if ($resultado === null || $maxGrupo < $resultado) $resultado = $maxGrupo;
    }
    return $resultado;
}

$indicadores = array();
$general = null;
foreach ($MAPA as $clave => $grupos) {
    $porPais = array();
    $fecha = null;
    foreach ($fechas as $p => $conceptosPais) {
        $f = fechaIndicador($conceptosPais, $grupos);
        $porPais[$p] = $f;
        if ($f !== null && ($fecha === null || $f < $fecha)) $fecha = $f;
    }
    ksort($porPais);
    $indicadores[$clave] = array('fecha' => $fecha, 'paises' => (object)$porPais);
    if ($fecha !== null && ($general === null || $fecha > $general)) $general = $fecha;
}

responder(array(
    'pais'          => $pais,
    'fecha_general' => $general,
    'indicadores'   => (object)$indicadores,
));

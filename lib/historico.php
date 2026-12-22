<?php
// Vista "Histórico": los mismos indicadores del Resumen gráfico, pero mes a mes en vez de acumulados por año.
// Usa obtenerMensualPorPais() y las mismas reglas de lib/resumen_anual.php (incluida la de datos incompletos).

// Un mes: array(valores, sin, parcial), o null si ningún país tiene datos de ese mes.
function valoresMensuales($datos, $paises, $archivo, $anio, $mes, $corte) {
    $componentes = array('leads', 'inversion', 'brutas', 'agentes', 'marketing', 'ventas');
    $suma = array();
    $sin = array();
    $parcial = array();
    $conDatos = 0;

    foreach ($paises as $pais) {
        if (!isset($datos[$pais])) continue;   // país sin datos en ninguna fuente

        // HISTORICO = el real: mes cerrado del CMU y, donde no hay CMU (mes en curso), el REAL_MES
        $fuente = $archivo;
        if ($archivo === 'HISTORICO') {
            $fuente = isset($datos[$pais]['CMU'][$anio][$mes]) ? 'CMU' : 'REAL_MES';
        }
        if (!isset($datos[$pais][$fuente][$anio][$mes])) {
            foreach ($componentes as $c) $parcial[$c][$pais] = true;
            continue;
        }
        $conDatos++;
        $t = $datos[$pais][$fuente][$anio][$mes];

        // CMU: lo que no trae (México) se completa con REAL_MES del mismo mes
        if ($fuente === 'CMU') {
            $real = isset($datos[$pais]['REAL_MES'][$anio][$mes]) ? $datos[$pais]['REAL_MES'][$anio][$mes] : null;
            $t = completarCmuConReal($t, $real);
        }
        $ind = calcularIndicadores($t, $fuente, 1, $fuente === 'CMU');

        $valores = array(
            'leads'     => $ind['leads'],
            'inversion' => $ind['inversion'],
            'brutas'    => $ind['brutas'],
            'agentes'   => $ind['agentes'],
            'marketing' => (isset($t['MARKETING COST']) || $ind['inversion'] !== null) ? $ind['marketing_cost'] : null,
            'ventas'    => (isset($t['SALES COST']) || isset($t['COSTO DE PERSONAL'])) ? $ind['sales_cost'] : null,
        );
        foreach ($valores as $c => $v) {
            if ($v === null) {
                $sin[$c][$pais] = true;
                continue;
            }
            $suma[$c] = (isset($suma[$c]) ? $suma[$c] : 0) + $v;
        }
        if ($ind['netas'] !== null) $suma['netas'] = (isset($suma['netas']) ? $suma['netas'] : 0) + $ind['netas'];
        $suma['total'] = (isset($suma['total']) ? $suma['total'] : 0) + $ind['sac_mas_mac'];
    }
    if ($conDatos === 0) return null;

    // LPA es por día: el mes cuenta 30 días; en el mes del corte del Real solo cuentan los días transcurridos
    $dias = (($archivo === 'REAL_MES' || $archivo === 'HISTORICO') && sprintf('%04d-%02d', $anio, $mes) === substr($corte, 0, 7))
          ? (int)substr($corte, 8, 2) : DIAS_MES_LPA;

    $g = function ($c) use ($suma) { return isset($suma[$c]) ? $suma[$c] : null; };
    $valores = indicadoresAcumulados(array(
        'leads' => $g('leads'), 'inversion' => $g('inversion'), 'brutas' => $g('brutas'), 'netas' => $g('netas'),
        'agentes' => $g('agentes'), 'marketing' => $g('marketing'), 'ventas' => $g('ventas'), 'total' => $g('total'),
    ), 1, $dias);

    list($valores, $avisoSin, $avisoParcial) = aplicarAvisos($valores, $sin, $parcial, $conDatos);

    return array('valores' => $valores, 'sin' => $avisoSin, 'parcial' => $avisoParcial);
}

// Doce meses de un año: cada uno con sus indicadores y avisos, o null si no hay datos de ese mes
function serieMensualAnio($datos, $paises, $archivo, $anio, $corte) {
    $meses = array();
    for ($mes = 1; $mes <= 12; $mes++) {
        $meses[] = valoresMensuales($datos, $paises, $archivo, $anio, $mes, $corte);
    }
    return $meses;
}

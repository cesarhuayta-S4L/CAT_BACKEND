<?php
// Vista "Histórico": los mismos indicadores del Resumen gráfico, pero mes a mes en vez de acumulados por año.
// Usa obtenerMensualPorPais() y las mismas reglas de lib/resumen_anual.php.
// Si a algún país seleccionado le falta un componente en un mes, ese indicador queda en null (no se muestra un total incompleto).

function valoresMensuales($datos, $paises, $archivo, $anio, $mes, $corte) {
    $n = count($paises);
    $suma = array();
    $conteo = array();
    $hayDatos = false;

    foreach ($paises as $pais) {
        // HISTORICO = el real: mes cerrado del CMU y, donde no hay CMU (mes en curso), el REAL_MES
        $fuente = $archivo;
        if ($archivo === 'HISTORICO') {
            $fuente = isset($datos[$pais]['CMU'][$anio][$mes]) ? 'CMU' : 'REAL_MES';
        }
        if (!isset($datos[$pais][$fuente][$anio][$mes])) continue;
        $t = $datos[$pais][$fuente][$anio][$mes];

        // CMU: lo que no trae (México) se completa con REAL_MES del mismo mes
        if ($fuente === 'CMU') {
            $real = isset($datos[$pais]['REAL_MES'][$anio][$mes]) ? $datos[$pais]['REAL_MES'][$anio][$mes] : null;
            $t = completarCmuConReal($t, $real);
        }
        $ind = calcularIndicadores($t, $fuente, 1, $fuente === 'CMU');

        $componentes = array(
            'leads'     => $ind['leads'],
            'inversion' => $ind['inversion'],
            'brutas'    => $ind['brutas'],
            'netas'     => $ind['netas'],
            'agentes'   => $ind['agentes'],
            'marketing' => (isset($t['MARKETING COST']) || $ind['inversion'] !== null) ? $ind['marketing_cost'] : null,
            'ventas'    => (isset($t['SALES COST']) || isset($t['COSTO DE PERSONAL'])) ? $ind['sales_cost'] : null,
            'total'     => $ind['sac_mas_mac'],
        );
        foreach ($componentes as $c => $v) {
            if ($v === null) continue;
            $suma[$c] = (isset($suma[$c]) ? $suma[$c] : 0) + $v;
            $conteo[$c] = (isset($conteo[$c]) ? $conteo[$c] : 0) + 1;
        }
        $hayDatos = true;
    }
    if (!$hayDatos) return null;

    // Un componente vale solo si lo trajeron todos los países seleccionados
    $g = function ($c) use ($suma, $conteo, $n) {
        return (isset($suma[$c]) && $conteo[$c] === $n) ? $suma[$c] : null;
    };
    $leads = $g('leads');
    $inversion = $g('inversion');
    $brutas = $g('brutas');
    $netas = $g('netas');
    $agentes = $g('agentes');
    $marketing = $g('marketing');
    $ventas = $g('ventas');
    $total = ($marketing === null || $ventas === null) ? null : $g('total');

    // LPA es por día; en el mes del corte del Real solo cuentan los días transcurridos
    $dias = (($archivo === 'REAL_MES' || $archivo === 'HISTORICO') && sprintf('%04d-%02d', $anio, $mes) === substr($corte, 0, 7))
          ? (int)substr($corte, 8, 2) : cal_days_in_month(CAL_GREGORIAN, $mes, $anio);

    return array(
        'leads'          => $leads,
        'cpl'            => ($inversion === null) ? null : dividir($inversion * 1000000, $leads),
        'inversion'      => $inversion,
        'brutas'         => $brutas,
        'netas'          => $netas,
        'cr'             => dividir($brutas, $leads),
        'agentes'        => $agentes,
        'vpa'            => dividir($brutas, $agentes),
        'lpa'            => dividir(dividir($leads, $agentes), $dias),
        'marketing_cost' => $marketing,
        'sales_cost'     => $ventas,
        'sac_mas_mac'    => $total,
        'mac'            => dividir($marketing, $brutas),
        'mac_neto'       => dividir($marketing, $netas),
        'sac'            => dividir($ventas, $brutas),
        'sac_neto'       => dividir($ventas, $netas),
        'cac_bruto'      => dividir($total, $brutas),
        'cac_neto'       => dividir($total, $netas),
    );
}

// Doce meses de un año: cada uno es un arreglo de indicadores, o null si no hay datos de ese mes
function serieMensualAnio($datos, $paises, $archivo, $anio, $corte) {
    $meses = array();
    for ($mes = 1; $mes <= 12; $mes++) {
        $meses[] = valoresMensuales($datos, $paises, $archivo, $anio, $mes, $corte);
    }
    return $meses;
}

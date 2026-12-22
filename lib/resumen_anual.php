<?php

define('PAISES_RESUMEN_ANUAL', 'ARGENTINA,COLOMBIA,DOMINICANA,ECUADOR,MEXICO,PERU,USA');
define('PRIMER_ANIO_RESUMEN', 2023);

function obtenerMensualPorPais($paises, $anio, $corte) {
    $marcas = implode(',', array_fill(0, count($paises), '?'));
    $sql = "SELECT pais, archivo, YEAR(fecha) AS anio, MONTH(fecha) AS mes, concepto,
                   SUM(valor_final) AS suma,
                   AVG(valor_final) AS promedio,
                   SUBSTRING_INDEX(GROUP_CONCAT(CASE WHEN concepto = 'AGENTES FINAL TOTAL' THEN valor_final END
                                                ORDER BY fecha DESC), ',', 1) AS cierre
            FROM datos_cac_dia
            WHERE pais IN ($marcas) AND fecha BETWEEN ? AND ?
              AND archivo IN ('CMU', 'BUDGET', 'REBUDGET', 'FORECAST', 'REAL_MES')
              AND (archivo <> 'REAL_MES' OR fecha <= ?)
              AND valor_final IS NOT NULL
            GROUP BY pais, archivo, anio, mes, concepto";

    $params = array_merge($paises, array(PRIMER_ANIO_RESUMEN . '-01-01', "$anio-12-31", $corte));
    $filas = consultar($sql, str_repeat('s', count($params)), $params);
    if ($filas === false) return false;

    $datos = array();
    foreach ($filas as $f) {
        $pais     = strtoupper(trim($f['pais']));
        $archivo  = strtoupper(trim($f['archivo']));
        $concepto = strtoupper(trim($f['concepto']));
        $promedio = (float)$f['promedio'];

        if ($archivo === 'REAL_MES' && $concepto === 'AGENTES FINAL TOTAL' && $f['cierre'] !== null) {
            $promedio = (float)$f['cierre'];
        }
        $datos[$pais][$archivo][(int)$f['anio']][(int)$f['mes']][$concepto] = array('suma' => (float)$f['suma'], 'promedio' => $promedio);
    }
    return $datos;
}

function seriesResumenAnual($anio) {
    $series = array();
    for ($a = PRIMER_ANIO_RESUMEN; $a <= $anio; $a++) {
        $series[] = array('id' => "cmu$a", 'tipo' => 'cmu', 'archivo' => 'CMU', 'anio' => $a);
    }
    foreach (array('budget' => 'BUDGET', 'rebudget' => 'REBUDGET', 'forecast' => 'FORECAST', 'real' => 'REAL_MES') as $tipo => $archivo) {
        $series[] = array('id' => "$tipo$anio", 'tipo' => $tipo, 'archivo' => $archivo, 'anio' => $anio);
    }
    return $series;
}

// Componentes que usa cada indicador. Si a un país le falta uno por completo, el indicador no se muestra.
function dependenciasIndicadores() {
    return array(
        'leads' => array('leads'), 'cpl' => array('leads', 'inversion'), 'inversion' => array('inversion'),
        'brutas' => array('brutas'), 'netas' => array('brutas'), 'cr' => array('leads', 'brutas'),
        'agentes' => array('agentes'), 'vpa' => array('brutas', 'agentes'), 'lpa' => array('leads', 'agentes'),
        'marketing_cost' => array('marketing'), 'sales_cost' => array('ventas'), 'sac_mas_mac' => array('marketing', 'ventas'),
        'mac' => array('marketing', 'brutas'), 'mac_neto' => array('marketing', 'brutas'),
        'sac' => array('ventas', 'brutas'), 'sac_neto' => array('ventas', 'brutas'),
        'cac_bruto' => array('marketing', 'ventas', 'brutas'), 'cac_neto' => array('marketing', 'ventas', 'brutas'),
    );
}

// Indicadores a partir de los totales del período ya acumulados ($t) y del tiempo que cubre.
// Todo es suma ÷ suma; el VPA y el LPA usan el promedio de agentes del período:
//   VPA = matrículas ÷ agentes promedio ÷ meses       LPA = leads ÷ agentes promedio ÷ $dias
function indicadoresAcumulados($t, $meses, $dias) {
    return array(
        'leads'          => $t['leads'],
        'cpl'            => ($t['inversion'] === null) ? null : dividir($t['inversion'] * 1000000, $t['leads']),
        'inversion'      => $t['inversion'],
        'brutas'         => $t['brutas'],
        'netas'          => $t['netas'],
        'cr'             => dividir($t['brutas'], $t['leads']),
        'agentes'        => $t['agentes'],
        'vpa'            => dividir(dividir($t['brutas'], $t['agentes']), $meses),
        'lpa'            => dividir(dividir($t['leads'], $t['agentes']), $dias),
        'marketing_cost' => $t['marketing'],
        'sales_cost'     => $t['ventas'],
        'sac_mas_mac'    => $t['total'],
        'mac'            => dividir($t['marketing'], $t['brutas']),
        'mac_neto'       => dividir($t['marketing'], $t['netas']),
        'sac'            => dividir($t['ventas'], $t['brutas']),
        'sac_neto'       => dividir($t['ventas'], $t['netas']),
        'cac_bruto'      => dividir($t['total'], $t['brutas']),
        'cac_neto'       => dividir($t['total'], $t['netas']),
    );
}

// Regla común del Resumen gráfico y del Histórico para datos incompletos:
//   $sin     = países que tienen datos pero no un componente  -> el indicador queda en null
//   $parcial = países a los que les faltan meses o el escenario -> el valor se muestra, marcado con *
// Devuelve array(valores, sin, parcial); sin y parcial indexados por indicador.
function aplicarAvisos($valores, $sin, $parcial, $conDatos) {
    $avisoSin = array();
    $avisoParcial = array();
    foreach (dependenciasIndicadores() as $metrica => $deps) {
        $s = array();
        $p = array();
        foreach ($deps as $c) {
            if (isset($sin[$c])) $s += $sin[$c];
            if (isset($parcial[$c])) $p += $parcial[$c];
        }
        if (count($s) > 0 || $conDatos === 0) $valores[$metrica] = null;
        if (count($s) > 0) $avisoSin[$metrica] = array_keys($s);
        if (count($p) > 0 && $conDatos > 0) $avisoParcial[$metrica] = array_keys($p);
    }
    return array($valores, (object)$avisoSin, (object)$avisoParcial);
}

// Una columna: acumula los meses de todos los países.
function calcularSerieAnual($datos, $paises, $archivo, $anio, $corte) {
    $componentes = array('leads', 'inversion', 'brutas', 'agentes', 'marketing', 'ventas');
    $meses = array();   // [mes][componente] => suma de los países
    $sin = array();
    $parcial = array();
    $conDatos = 0;
    $ultimoMes = 0;

    foreach ($paises as $pais) {
        if (!isset($datos[$pais])) continue;   // país sin datos en ninguna fuente
        if (!isset($datos[$pais][$archivo][$anio])) {
            foreach ($componentes as $c) $parcial[$c][$pais] = true;
            continue;
        }
        $conDatos++;
        $porMes = $datos[$pais][$archivo][$anio];
        $tiene = array_fill_keys($componentes, 0);

        foreach ($porMes as $mes => $t) {
            // CMU: lo que no trae (México) se completa con REAL_MES del mismo mes
            if ($archivo === 'CMU') {
                $real = isset($datos[$pais]['REAL_MES'][$anio][$mes]) ? $datos[$pais]['REAL_MES'][$anio][$mes] : null;
                $t = completarCmuConReal($t, $real);
            }
            $ind = calcularIndicadores($t, $archivo, 1, $archivo === 'CMU');

            $valores = array(
                'leads'     => $ind['leads'],
                'inversion' => $ind['inversion'],
                'brutas'    => $ind['brutas'],
                'agentes'   => $ind['agentes'],
                'marketing' => (isset($t['MARKETING COST']) || $ind['inversion'] !== null) ? $ind['marketing_cost'] : null,
                'ventas'    => (isset($t['SALES COST']) || isset($t['COSTO DE PERSONAL'])) ? $ind['sales_cost'] : null,
            );
            foreach ($valores as $c => $v) {
                if ($v === null) continue;
                $tiene[$c]++;
                $meses[$mes][$c] = (isset($meses[$mes][$c]) ? $meses[$mes][$c] : 0) + $v;
            }
            // Netas y gasto total se acumulan aparte: no son componentes de los que dependa la validación
            if ($ind['netas'] !== null) {
                $meses[$mes]['netas'] = (isset($meses[$mes]['netas']) ? $meses[$mes]['netas'] : 0) + $ind['netas'];
            }
            $meses[$mes]['total'] = (isset($meses[$mes]['total']) ? $meses[$mes]['total'] : 0) + $ind['sac_mas_mac'];
            if ($mes > $ultimoMes) $ultimoMes = $mes;
        }

        foreach ($componentes as $c) {
            if ($tiene[$c] === 0) $sin[$c][$pais] = true;
            else if ($tiene[$c] < count($porMes)) $parcial[$c][$pais] = true;
        }
    }

    $suma = function ($c) use ($meses) {
        $s = null;
        foreach ($meses as $m) if (isset($m[$c])) $s = ($s === null ? 0 : $s) + $m[$c];
        return $s;
    };

    // Agentes: promedio de los meses con dato
    $sAgentes = 0;
    $nAgentes = 0;
    foreach ($meses as $m) {
        if (!isset($m['agentes'])) continue;
        $sAgentes += $m['agentes'];
        $nAgentes++;
    }

    // Meses que cubre la columna (para el VPA): un mes completo cuenta 1; el mes del corte del Real, solo sus días transcurridos.
    // El LPA anual se divide entre 30, igual que el reporte en Excel.
    $mesesCubiertos = 0;
    foreach (array_keys($meses) as $mes) {
        if ($archivo === 'REAL_MES' && sprintf('%04d-%02d', $anio, $mes) === substr($corte, 0, 7)) {
            $mesesCubiertos += (int)substr($corte, 8, 2) / cal_days_in_month(CAL_GREGORIAN, $mes, $anio);
        } else {
            $mesesCubiertos += 1;
        }
    }

    $valores = indicadoresAcumulados(array(
        'leads'     => $suma('leads'),
        'inversion' => $suma('inversion'),
        'brutas'    => $suma('brutas'),
        'netas'     => $suma('netas'),
        'agentes'   => $nAgentes > 0 ? $sAgentes / $nAgentes : null,
        'marketing' => $suma('marketing'),
        'ventas'    => $suma('ventas'),
        'total'     => $suma('total'),
    ), $mesesCubiertos, DIAS_MES_LPA);

    list($valores, $avisoSin, $avisoParcial) = aplicarAvisos($valores, $sin, $parcial, $conDatos);

    return array(
        'hasta_mes' => $ultimoMes,
        'valores'   => $valores,
        'sin'       => $avisoSin,
        'parcial'   => $avisoParcial,
    );
}

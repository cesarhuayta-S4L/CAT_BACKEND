<?php
function suma($t, $c)  { return isset($t[$c]) ? $t[$c]['suma'] : null; }
function suma0($t, $c) { return isset($t[$c]) ? $t[$c]['suma'] : 0; }
function prom($t, $c)  { return isset($t[$c]) ? $t[$c]['promedio'] : null; }
function dividir($a, $b) { return ($a === null || $b === null || $b == 0) ? null : $a / $b; }

// Cantidad de días calendario del rango (ambos extremos incluidos); mínimo 1
function diasRango($desde, $hasta) {
    $n = (int)floor((strtotime($hasta) - strtotime($desde)) / 86400) + 1;
    return $n < 1 ? 1 : $n;
}

// Para el LPA, todo mes completo cuenta 30 días (igual que el reporte en Excel)
define('DIAS_MES_LPA', 30);

// Días con los que se calcula el LPA de un rango: el mes calendario completo cuenta 30; un rango parcial, sus días reales
function diasLpa($desde, $hasta) {
    if (substr($desde, 8, 2) === '01' && $hasta === date('Y-m-t', strtotime($desde))) return DIAS_MES_LPA;
    return diasRango($desde, $hasta);
}

// $dias: días del periodo; el LPA se expresa por día (leads / agentes / días). 1 = cálculo diario.
function calcularIndicadores($t, $archivo = '', $dias = 1, $cplPorInversion = false) {
    $leads        = suma($t, 'LEADS');
    $iva          = prom($t, 'IVA');

    $tasaIva   = ($iva !== null && $iva > 0) ? $iva : 0.16;
    $cplConIva = prom($t, 'CPL CON IVA');
    
    if (in_array($archivo, ['REAL_MES', 'FORECAST', 'FORECAST_PERIODO', 'CMU', 'ESTIMADO']) && $cplConIva === null && $leads > 0) {
        $inv_temp = suma($t, 'INVERSION (MILLONES)');
        if ($inv_temp !== null) $cplConIva = $inv_temp / $leads * (1 + $tasaIva);
    }
    
    $cplSinIva = ($cplConIva === null) ? null : $cplConIva / (1 + $tasaIva);

    $inversionUsd = in_array($archivo, ['CMU', 'REAL_MES', 'FORECAST', 'FORECAST_PERIODO', 'ESTIMADO']) ? suma($t, 'INVERSION (MILLONES)') : null;

    // Rebudget sin CPL propio: la inversión (millones) viene como total mensual repetido cada día, por eso se promedia
    if ($archivo === 'REBUDGET' && $cplSinIva === null && $leads > 0) {
        $invMes = prom($t, 'INVERSION (MILLONES)');
        if ($invMes !== null) $inversionUsd = $invMes * 1000000;
    }

    // Forecast, AA y Rebudget: el CPL es la inversión del propio escenario entre sus leads
    if ((in_array($archivo, ['FORECAST', 'FORECAST_PERIODO']) || $cplPorInversion || $archivo === 'REBUDGET')
        && $inversionUsd !== null && $leads > 0) {
        $cplSinIva = $inversionUsd / $leads;
    }

    if ($inversionUsd === null) {
        $inversionUsd = ($leads === null || $cplSinIva === null) ? null : $leads * $cplSinIva;
    }
    $inversion    = ($inversionUsd === null) ? null : $inversionUsd / 1000000;
    
    $brutas       = suma($t, 'MATRICULAS');
    $netas        = ($brutas === null) ? null : $brutas - suma0($t, 'CANCELACIONES');
    
    $agInicio     = prom($t, 'AGENTES INICIO TOTAL');
    $agFinal      = prom($t, 'AGENTES FINAL TOTAL');
    $agentes      = ($agInicio !== null && $agFinal !== null) ? ($agInicio + $agFinal) / 2
                  : ($agInicio !== null ? $agInicio : $agFinal);

    $marketingDirecto = suma($t, 'MARKETING COST');
    if ($marketingDirecto !== null) {
        $marketing = $marketingDirecto;
    } else {
        $marketing = ($inversionUsd === null ? 0 : $inversionUsd)
                   + suma0($t, 'REMUNERACIONES MAC')
                   + suma0($t, 'BRANDING')
                   + suma0($t, 'TELEFONO MAC')
                   + suma0($t, 'OTROS GASTOS MAC')
                   + suma0($t, 'TELEFONIA MAC');
    }

    $ventasDirecto = suma($t, 'SALES COST');
    if ($ventasDirecto !== null) {
        $ventas = $ventasDirecto;
    } else {
        $telefonoSac = ($archivo === 'CMU') ? suma($t, 'TELEFONO') : null;
        if ($telefonoSac === null) {
            $costoTel    = prom($t, 'COSTO DE TELEFONO POR LEAD');
            $telefonoSac = ($costoTel !== null && $leads !== null) ? $costoTel * $leads : 0;
        }

        $ventas = suma0($t, 'COSTO DE PERSONAL')
                + ($archivo === 'CMU' ? 0 : suma0($t, 'REMUNERACIONES SOPORTE'))
                + suma0($t, 'TERCEROS')
                + suma0($t, 'OTROS GASTOS SAC')
                + suma0($t, 'BOLSA MILLONARIA')
                + suma0($t, 'BONOS ADICIONALES')
                + $telefonoSac;
    }

    $sacMasMac = $marketing + $ventas + suma0($t, 'ADICIONAL GERA');

    return array(
        'leads'          => $leads,
        'cpl'            => $cplSinIva,
        'inversion'      => $inversion,
        'iva'            => $iva,
        'brutas'         => $brutas,
        'netas'          => $netas,
        'cr'             => dividir($brutas, $leads),
        'agentes'        => $agentes,
        'vpa'            => dividir($brutas, $agentes),
        'lpa'            => dividir(dividir($leads, $agentes), $dias),
        'marketing_cost' => $marketing,
        'sales_cost'     => $ventas,
        'mac'            => dividir($marketing, $brutas),
        'sac'            => dividir($ventas, $brutas),
        'cac_bruto'      => dividir($sacMasMac, $brutas),
        'cac_neto'       => dividir($sacMasMac, $netas),
        'sac_mas_mac'    => $sacMasMac,
        // TP y FMP: suma del rango entre las matrículas del rango
        'tp'             => dividir(suma($t, 'TP'), $brutas),
        'fmp'            => dividir(suma($t, 'FMP'), $brutas)
    );
}

function consolidarIndicadores($lista, $dias = 1) {
    if (count($lista) === 0) return calcularIndicadores(array());
    if (count($lista) === 1) return $lista[0]; 

    $suma = array(
        'leads' => 0, 'inversion' => 0, 'brutas' => 0, 'netas' => 0,
        'agentes' => 0, 'marketing_cost' => 0, 'sales_cost' => 0, 'sac_mas_mac' => 0
    );

    foreach ($lista as $ind) {
        $suma['leads']          += (float)$ind['leads'];
        $suma['inversion']      += (float)$ind['inversion'];
        $suma['brutas']         += (float)$ind['brutas'];
        $suma['netas']          += (float)$ind['netas'];
        $suma['agentes']        += (float)$ind['agentes'];
        $suma['marketing_cost'] += (float)$ind['marketing_cost'];
        $suma['sales_cost']     += (float)$ind['sales_cost'];
        $suma['sac_mas_mac']    += (float)$ind['sac_mas_mac'];
    }

    // TP y FMP: solo cuentan las matrículas de los países que tienen ese dato
    $porMatricula = array();
    foreach (array('tp', 'fmp') as $k) {
        $monto = 0;
        $matriculas = 0;
        foreach ($lista as $ind) {
            if ($ind[$k] === null) continue;
            $monto      += $ind[$k] * $ind['brutas'];
            $matriculas += $ind['brutas'];
        }
        $porMatricula[$k] = dividir($monto, $matriculas);
    }

    $inversionUsd = $suma['inversion'] * 1000000;
    
    return array(
        'leads'          => $suma['leads'],
        'cpl'            => dividir($inversionUsd, $suma['leads']),
        'inversion'      => $suma['inversion'],
        'iva'            => null,
        'brutas'         => $suma['brutas'],
        'netas'          => $suma['netas'],
        'cr'             => dividir($suma['brutas'], $suma['leads']),
        'agentes'        => $suma['agentes'],
        'vpa'            => dividir($suma['brutas'], $suma['agentes']),
        'lpa'            => dividir(dividir($suma['leads'], $suma['agentes']), $dias),
        'marketing_cost' => $suma['marketing_cost'],
        'sales_cost'     => $suma['sales_cost'],
        'mac'            => dividir($suma['marketing_cost'], $suma['brutas']),
        'sac'            => dividir($suma['sales_cost'], $suma['brutas']),
        'cac_bruto'      => dividir($suma['sac_mas_mac'], $suma['brutas']),
        'cac_neto'       => dividir($suma['sac_mas_mac'], $suma['netas']),
        'sac_mas_mac'    => $suma['sac_mas_mac'],
        'tp'             => $porMatricula['tp'],
        'fmp'            => $porMatricula['fmp']
    );
}
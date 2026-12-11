#!/usr/bin/env node
/**
 * relleno-ia-contrato - puerta del CABLEADO del boton "Relleno IA" (inpainting MAT)
 * en la ficha del comprador.
 *
 * Cubre el cableado (regex sobre el fuente = wiring, politica spec 048) y un
 * check conductual de la allowlist del `SelectorPMU` (si `rellenoIa`/`iaMotor`/`ia`
 * no estan en la lista se descartan EN SILENCIO: mismo bug que `onRecorte`).
 *
 *   node tests/relleno-ia-contrato.test.js  ->  RELLENO IA CONTRATO OK (N checks)
 */
'use strict';

const fs = require('fs');
const path = require('path');
const RAIZ = path.resolve(__dirname, '..');
const SelectorPMU = require(path.join(RAIZ, 'assets', 'selector-pmu.js'));

let checks = 0;
let fallos = 0;
function check(nombre, cond, detalle) {
    checks++;
    if (!cond) { fallos++; }
    console.log((cond ? '  OK   ' : '  FALLA ') + nombre
        + ((!cond && detalle !== undefined) ? '  [' + detalle + ']' : ''));
}
function grupo(nombre) { console.log('\n== ' + nombre + ' =='); }
function leer(rel) { return fs.readFileSync(path.join(RAIZ, rel), 'utf8'); }

/* ---- SelectorPMU: allowlist de config (conductual) ---- */
grupo('SelectorPMU: allowlist de config IA');
const sel = new SelectorPMU(null, {
    finalW: 100, finalH: 100,
    rellenoIa: true, iaMotor: 'lama',
    ia: { ajaxUrl: 'https://x/amp', nonce: 'abc' }
});
check('rellenoIa llega a config', sel.config.rellenoIa === true);
check('iaMotor llega (lama)', sel.config.iaMotor === 'lama');
check('ia (puente) llega a config', !!sel.config.ia && sel.config.ia.nonce === 'abc');
const selDef = new SelectorPMU(null, { finalW: 100, finalH: 100 });
check('sin rellenoIa -> false (default)', selDef.config.rellenoIa === false);
check('sin iaMotor -> mat (default)', selDef.config.iaMotor === 'mat');
check('sin ia -> null (default)', selDef.config.ia === null);
check('iaMotor desconocido cae a mat',
    (new SelectorPMU(null, { finalW: 100, finalH: 100, iaMotor: 'fooocus' })).config.iaMotor === 'mat');

/* ---- selector-pmu.js: boton + metodos + endpoints (wiring) ---- */
grupo('selector-pmu.js: boton y flujo');
const selSrc = leer('assets/selector-pmu.js');
check('boton spmu-fondo-ia en el HTML', selSrc.indexOf('spmu-fondo-ia') !== -1);
check('metodo _rellenarIA', selSrc.indexOf('_rellenarIA') !== -1);
check('metodo _consultarDisponibilidadIA', selSrc.indexOf('_consultarDisponibilidadIA') !== -1);
check('metodo _enviarIAPc', selSrc.indexOf('_enviarIAPc') !== -1);
check('metodo _recibirIAPc', selSrc.indexOf('_recibirIAPc') !== -1);
check('usa endpoint pmu_ia_estado', selSrc.indexOf("'pmu_ia_estado'") !== -1);
check('usa endpoint pmu_ia_inicio', selSrc.indexOf("'pmu_ia_inicio'") !== -1);
check('usa endpoint pmu_ia_trabajo_estado', selSrc.indexOf("'pmu_ia_trabajo_estado'") !== -1);
check('usa endpoint pmu_ia_trabajo_resultado', selSrc.indexOf("'pmu_ia_trabajo_resultado'") !== -1);
check('verifica opacidad de la salida', selSrc.indexOf('_blobEsOpaco') !== -1);
check('verifica huecos del lienzo', selSrc.indexOf('_blobTieneHuecos') !== -1);
check('carga la salida como imagen actual', selSrc.indexOf('relleno-ia.webp') !== -1);

/* ---- cargador-pmu.js: pasa los flags al selector (wiring) ---- */
grupo('cargador-pmu.js: puente al selector');
const carSrc = leer('assets/cargador-pmu.js');
check('normaliza rellenoIa', carSrc.indexOf('rellenoIa') !== -1);
check('normaliza iaMotor', carSrc.indexOf('iaMotor') !== -1);
check('pasa ia (puente) al selector', /ia:\s*\(global\.PMU_FICHA/.test(carSrc));
check('pasa rellenoIa al selector', /rellenoIa:\s*r\.rellenoIa/.test(carSrc));

/* ---- tienda.js: normalizador de la ficha (wiring) ---- */
grupo('tienda.js: normalizarRanura');
const tieSrc = leer('assets/tienda.js');
check('normalizarRanura publica rellenoIa', tieSrc.indexOf('rellenoIa:') !== -1);
check('normalizarRanura publica iaMotor', tieSrc.indexOf('iaMotor:') !== -1);
check('rellenoIa cae a defCampo.relleno_ia', tieSrc.indexOf('defCampo.relleno_ia') !== -1);

/* ---- PHP: handlers compradores + seguridad + puente + flags ---- */
grupo('personalizador-pdf.php: backend IA comprador');
const php = leer('personalizador-pdf.php');
check('registra wp_ajax_pmu_ia_estado', php.indexOf("wp_ajax_pmu_ia_estado") !== -1);
check('registra nopriv pmu_ia_inicio', php.indexOf("wp_ajax_nopriv_pmu_ia_inicio") !== -1);
check('registra nopriv pmu_ia_trabajo_resultado', php.indexOf("wp_ajax_nopriv_pmu_ia_trabajo_resultado") !== -1);
check('metodo seguridad_ia', php.indexOf('function seguridad_ia') !== -1);
check('handle_ia_estado_comprador', php.indexOf('function handle_ia_estado_comprador') !== -1);
check('los 4 handlers IA usan seguridad_ia', (php.match(/seguridad_ia\('personalizador_pdf_ia_trabajo'\)/g) || []).length === 4);
check('publica puente PMU_FICHA.ia', /'ia' => \[/.test(php));
check('wp_create_nonce pmu_ia en el puente', php.indexOf("wp_create_nonce('pmu_ia')") !== -1);
check('campos_panel publica relleno_ia', php.indexOf("'relleno_ia' =>") !== -1);
check('campos_panel publica ia_motor', php.indexOf("'ia_motor' =>") !== -1);
check('health del servicio IA', php.indexOf("'/health'") !== -1);

/* ---- class-pmu-uploads.php: persiste los flags en datos.json ---- */
grupo('class-pmu-uploads.php: datos.json');
const up = leer('inc/class-pmu-uploads.php');
check('normalizar_datos_campo: relleno_ia', up.indexOf("'relleno_ia' =>") !== -1);
check('normalizar_datos_campo: ia_motor', up.indexOf("'ia_motor' =>") !== -1);

console.log('\nRELLENO IA CONTRATO OK (' + checks + ' checks)');
if (fallos > 0) { process.exit(1); }
#!/usr/bin/env node
'use strict';

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const codigo = fs.readFileSync(path.join(__dirname, '..', 'assets', 'admin.js'), 'utf8');

function bloqueEntre(inicio, fin) {
    const desde = codigo.indexOf(inicio);
    const hasta = codigo.indexOf(fin, desde);
    assert(desde >= 0 && hasta > desde, 'No se encontro el bloque ' + inicio);
    return codigo.slice(desde, hasta);
}

const formatoEstado = bloqueEntre(
    '    function tiempoIA(',
    '    function trabajoIAPintar('
);
const gestorTrabajo = bloqueEntre(
    '    function ejecutarTrabajoIA(',
    "    window.addEventListener('beforeunload'"
);
const eventosSalida = bloqueEntre(
    "    window.addEventListener('beforeunload'",
    '    var trabajoCadena = null;'
);

function crearEntorno(post) {
    let siguienteTimer = 1;
    const timers = new Map();
    const trabajos = {};
    const contexto = {
        NONCES: {},
        pmuPost: post,
        trabajosIAActivos: 0,
        trabajosIAParaCancelar: trabajos,
        window: {
            setTimeout: function (fn) {
                const id = siguienteTimer++;
                timers.set(id, fn);
                return id;
            },
            clearTimeout: function (id) { timers.delete(id); }
        }
    };
    vm.createContext(contexto);
    vm.runInContext(
        formatoEstado + '\n' + gestorTrabajo
            + '\nthis.textoEstadoIA = textoEstadoIA; this.ejecutarTrabajoIA = ejecutarTrabajoIA;',
        contexto
    );
    return {
        contexto,
        timers,
        trabajos,
        avanzarTimer: function () {
            const entrada = timers.entries().next().value;
            if (!entrada) { return false; }
            timers.delete(entrada[0]);
            entrada[1]();
            return true;
        }
    };
}

function estado(estadoTrabajo, extra) {
    return Object.assign({
        job_id: '0123456789abcdef0123456789abcdef',
        estado: estadoTrabajo,
        fase: 'Procesando',
        posicion: null,
        transcurrido_seg: 8,
        porcentaje: null,
        eta_seg: null,
        estimacion_aproximada: false,
        error: ''
    }, extra || {});
}

async function vaciarPromesas() {
    await new Promise(resolve => setImmediate(resolve));
    await Promise.resolve();
}

async function main() {
    const llamadas = [];
    const estados = [];
    let cancelado = '';
    let finalizado = 0;
    const entorno = crearEntorno(function (accion, campos, nonce) {
        llamadas.push({accion, campos, nonce});
        if (accion === 'personalizador_pdf_ia_trabajo_inicio') {
            return Promise.resolve({data: {job_id: '0123456789abcdef0123456789abcdef'}});
        }
        if (accion === 'personalizador_pdf_ia_trabajo_estado') {
            return Promise.resolve({data: estado('queued', {posicion: 2})});
        }
        if (accion === 'personalizador_pdf_ia_trabajo_cancelar') {
            return Promise.resolve({data: estado('cancelled')});
        }
        throw new Error('Accion inesperada: ' + accion);
    });

    const controlador = entorno.contexto.ejecutarTrabajoIA({}, {
        onState: datos => estados.push(datos),
        onTerminal: valor => { cancelado = valor; },
        onFinish: () => { finalizado++; }
    }, 'nonce-seguro');
    await vaciarPromesas();
    assert.deepStrictEqual(llamadas.map(llamada => llamada.accion), [
        'personalizador_pdf_ia_trabajo_inicio',
        'personalizador_pdf_ia_trabajo_estado'
    ]);
    assert.strictEqual(llamadas[0].nonce, 'nonce-seguro');
    assert.strictEqual(entorno.contexto.trabajosIAActivos, 1);
    assert.strictEqual(entorno.trabajos['0123456789abcdef0123456789abcdef'], 'nonce-seguro');
    assert.match(entorno.contexto.textoEstadoIA(estados[0]), /En cola \(posicion 2\)/);
    assert.doesNotMatch(entorno.contexto.textoEstadoIA(estados[0]), /faltan aprox/);
    controlador.cancelar();
    await vaciarPromesas();
    assert.strictEqual(cancelado, 'cancelled');
    assert.strictEqual(finalizado, 1);
    assert.strictEqual(entorno.contexto.trabajosIAActivos, 0);
    assert.strictEqual(Object.keys(entorno.trabajos).length, 0);
    assert.strictEqual(llamadas[2].accion, 'personalizador_pdf_ia_trabajo_cancelar');
    assert.strictEqual(llamadas.every(llamada => llamada.nonce === 'nonce-seguro'), true);

    const estadosCancelacion = [];
    let estadoActivo = 0;
    const cancelacionActiva = crearEntorno(function (accion) {
        if (accion === 'personalizador_pdf_ia_trabajo_inicio') {
            return Promise.resolve({data: {job_id: '0123456789abcdef0123456789abcdef'}});
        }
        if (accion === 'personalizador_pdf_ia_trabajo_cancelar') {
            return Promise.resolve({data: estado('cancelling')});
        }
        if (accion === 'personalizador_pdf_ia_trabajo_estado') {
            return Promise.resolve({data: estado(estadoActivo++ === 0 ? 'running' : 'cancelled')});
        }
        throw new Error('Accion inesperada: ' + accion);
    });
    const controladorActivo = cancelacionActiva.contexto.ejecutarTrabajoIA({}, {
        onState: datos => estadosCancelacion.push(datos.estado),
        onTerminal: valor => { cancelado = valor; },
        onFinish: () => { finalizado++; }
    }, 'nonce-seguro');
    await vaciarPromesas();
    controladorActivo.cancelar();
    await vaciarPromesas();
    assert.deepStrictEqual(estadosCancelacion, ['running', 'cancelling']);
    assert.strictEqual(cancelacionActiva.avanzarTimer(), true);
    await vaciarPromesas();
    assert.strictEqual(cancelado, 'cancelled');
    assert.strictEqual(finalizado, 2);

    const flujo = [];
    const llamadasCompletado = [];
    const completado = crearEntorno(function (accion, campos, nonce) {
        llamadasCompletado.push({accion, campos, nonce});
        if (accion === 'personalizador_pdf_ia_trabajo_inicio') {
            return Promise.resolve({data: {job_id: '0123456789abcdef0123456789abcdef'}});
        }
        if (accion === 'personalizador_pdf_ia_trabajo_estado') {
            return Promise.resolve({data: estado('completed', {porcentaje: 95})});
        }
        if (accion === 'personalizador_pdf_ia_trabajo_resultado') {
            return Promise.resolve({data: {mime: 'image/webp', imagen_base64: 'd2VicA=='}});
        }
        throw new Error('Accion inesperada: ' + accion);
    });
    completado.contexto.ejecutarTrabajoIA({}, {
        onResult: datos => flujo.push(datos.mime),
        onFinish: () => flujo.push('finish')
    }, 'nonce-seguro');
    await vaciarPromesas();
    await vaciarPromesas();
    assert.deepStrictEqual(llamadasCompletado.map(llamada => llamada.accion), [
        'personalizador_pdf_ia_trabajo_inicio',
        'personalizador_pdf_ia_trabajo_estado',
        'personalizador_pdf_ia_trabajo_resultado'
    ]);
    assert.deepStrictEqual(flujo, ['image/webp', 'finish']);
    const texto = completado.contexto.textoEstadoIA(estado('running', {
        porcentaje: 95,
        eta_seg: 12,
        estimacion_aproximada: true
    }));
    assert.match(texto, /95%/);
    assert.doesNotMatch(texto, /100%/);

    const errores = [];
    let intento = 0;
    const reintento = crearEntorno(function (accion) {
        if (accion === 'personalizador_pdf_ia_trabajo_inicio') {
            return Promise.resolve({data: {job_id: '0123456789abcdef0123456789abcdef'}});
        }
        if (accion === 'personalizador_pdf_ia_trabajo_estado' && intento++ === 0) {
            return Promise.reject(new Error('conexion interrumpida'));
        }
        return Promise.resolve({data: estado('queued', {posicion: 1})});
    });
    reintento.contexto.ejecutarTrabajoIA({}, {
        onPollError: mensaje => errores.push(mensaje)
    }, 'nonce-seguro');
    await vaciarPromesas();
    assert.deepStrictEqual(errores, ['conexion interrumpida']);
    assert.strictEqual(reintento.avanzarTimer(), true);
    await vaciarPromesas();
    assert.strictEqual(intento, 2);

    const errorTerminal = [];
    const noExiste = crearEntorno(function (accion) {
        if (accion === 'personalizador_pdf_ia_trabajo_inicio') {
            return Promise.resolve({data: {job_id: '0123456789abcdef0123456789abcdef'}});
        }
        return Promise.reject(new Error('Este trabajo no pertenece a esta sesion del administrador o ya vencio.'));
    });
    noExiste.contexto.ejecutarTrabajoIA({}, {
        onError: mensaje => errorTerminal.push(mensaje),
        onFinish: () => errorTerminal.push('finish')
    }, 'nonce-seguro');
    await vaciarPromesas();
    assert.strictEqual(errorTerminal.length, 2);
    assert.strictEqual(errorTerminal[1], 'finish');
    assert.strictEqual(noExiste.timers.size, 0);
    assert.strictEqual(noExiste.contexto.trabajosIAActivos, 0);

    const salidas = [];
    const eventos = {};
    class FormDataFalso {
        constructor() { this.valores = {}; }
        set(clave, valor) { this.valores[clave] = valor; }
    }
    const salidaCtx = {
        trabajosIAActivos: 1,
        trabajosIAParaCancelar: {'0123456789abcdef0123456789abcdef': 'nonce-seguro'},
        NONCES: {},
        POST_URL: '/wp-admin/admin-post.php',
        FormData: FormDataFalso,
        navigator: {
            sendBeacon: function (url, datos) {
                salidas.push({url, datos: datos.valores});
                return true;
            }
        },
        console,
        window: {
            addEventListener: function (nombre, fn) { eventos[nombre] = fn; }
        }
    };
    vm.createContext(salidaCtx);
    vm.runInContext(eventosSalida, salidaCtx);
    let avisoSalida = false;
    const eventoAntesDeSalir = {
        preventDefault: function () { avisoSalida = true; },
        returnValue: undefined
    };
    eventos.beforeunload(eventoAntesDeSalir);
    assert.strictEqual(avisoSalida, true);
    assert.strictEqual(eventoAntesDeSalir.returnValue, '');
    eventos.pagehide();
    assert.strictEqual(salidas.length, 1);
    assert.strictEqual(salidas[0].url, '/wp-admin/admin-post.php');
    assert.strictEqual(salidas[0].datos.action, 'personalizador_pdf_ia_trabajo_cancelar');
    assert.strictEqual(salidas[0].datos._wpnonce, 'nonce-seguro');
    assert.strictEqual(salidas[0].datos.job_id, '0123456789abcdef0123456789abcdef');

    console.log('IA TRABAJOS UI OK (34 checks)');
}

main().catch(error => {
    console.error(error);
    process.exitCode = 1;
});

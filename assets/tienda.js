/**
 * tienda.js - Panel del comprador en la ficha (spec 004, T012/T014/T014b).
 *
 * - T012: monta los campos del catalogo (HTML/CSS con scope + script(ctx, root)
 *   en sandbox del propio campo) y recolecta el valor dual {valor, cliente}.
 * - T014: "Vista previa" resuelve plantillas [campoN] contra los valores,
 *   renderiza con RenderCore (TextMuyAPI.renderBatch paralelo), sube cada PNG
 *   al pool del item (action=personalizador_pdf_pool) y compone los mockups
 *   300x300 en una galeria con flechas.
 * - T014b: si un campo resulta array (o `repetir` esta activo), un PNG por
 *   instancia; con N != M (valores vs instancias) se avisa y SE BLOQUEA la
 *   generacion de ese PDF (nunca un PDF a medias).
 *
 * La logica pura (plantillas + conciliacion + hash) es testeable en Node:
 * require('assets/tienda.js') exporta solo las funciones puras (sin DOM).
 */
(function (global) {
    'use strict';

    /* ==================== Logica pura (testeable en Node) ==================== */

    /** Spec 019 (FR-005): cap por lado del tamano final de una ranura. */
    var PH_MAX = 3000;

    var PURO = {
        /**
         * Spec 019 (FR-002/004/005) + Spec 021 (D4/D6): tamano final y guia de
         * una ranura del cargador.
         * - `phsize`: 0 = `w`/`h` declarados (default); 1 = tamano del grupo
         *   base del PDF; 2 = el doble. Sin grupo asociado degrada a lo
         *   declarado y devuelve `aviso`.
         * - `forma`: `'rectangulo'` | `'circulo'` | `'cuadrado'` | `'ovalo'` |
         *   `'auto'` (alias aceptados: rect->rectangulo, circle->circulo,
         *   square->cuadrado, fit->auto; desconocida cae en `'rectangulo'`).
         * - `r`: 0|1 (habilita el boton Girar cuando el aspecto supera el 5%).
         * - `size`: escala de la guia principal dentro del placeholder (1 = 100%).
         * - `ox`, `oy`: offsets en porcentaje (-100..100, default 0).
         * - `fondo`: `'auto'` (detecta por bordes) | `'transparent'` | `'#rrggbb'`.
         * Puro: sin DOM.
         */
        normalizarRanura: function (ranura, defCampo) {
            var r = ranura || {};
            var w = Math.max(1, parseInt(r.w, 10) || 0);
            var h = Math.max(1, parseInt(r.h, 10) || 0);
            var mapaForma = {
                rectangulo: 'rectangulo', rect: 'rectangulo',
                circulo: 'circulo', circle: 'circulo',
                cuadrado: 'cuadrado', square: 'cuadrado',
                ovalo: 'ovalo',
                auto: 'auto', fit: 'auto'
            };
            var fCruda = r.forma === undefined || r.forma === null || r.forma === ''
                ? 'auto' : String(r.forma);
            var forma = mapaForma[fCruda] || 'rectangulo';
            var phsize = Math.max(0, Math.min(2, parseInt(r.phsize, 10) || 0));
            var aviso = '';
            if (phsize > 0) {
                var gw = defCampo ? (parseInt(defCampo.grupo_w, 10) || 0) : 0;
                var gh = defCampo ? (parseInt(defCampo.grupo_h, 10) || 0) : 0;
                if (gw > 0 && gh > 0) {
                    var k = phsize === 2 ? 2 : 1;
                    w = gw * k;
                    h = gh * k;
                } else {
                    aviso = 'phsize:' + phsize + ' sin grupo asociado en este PDF'
                        + ' (se usan ' + w + 'x' + h + ' declarados)';
                }
            } else {
                // Spec 028 (D7): con el lienzo declarado (`phsize: 0`) que NO es
                // el hueco del grupo, el Motor reencaja la composicion (encaja
                // con contain): lo que se ve en el modal no es lo que sale en el
                // PDF. Se avisa en la consola al montar (no bloquea).
                var gw0 = defCampo ? (parseInt(defCampo.grupo_w, 10) || 0) : 0;
                var gh0 = defCampo ? (parseInt(defCampo.grupo_h, 10) || 0) : 0;
                if (gw0 > 0 && gh0 > 0 && (gw0 !== w || gh0 !== h)) {
                    aviso = 'el lienzo declarado ' + w + 'x' + h + ' no es el hueco del grupo '
                        + gw0 + 'x' + gh0 + ': la composicion se reencajara (usa phsize: 1)';
                }
            }
            if (w > PH_MAX || h > PH_MAX) {
                var esc = Math.min(PH_MAX / w, PH_MAX / h);
                w = Math.max(1, Math.round(w * esc));
                h = Math.max(1, Math.round(h * esc));
                aviso = (aviso ? aviso + '; ' : '') + 'acotado a ' + w + 'x' + h + ' (PH_MAX)';
            }
            var size = parseFloat(r.size);
            if (!isFinite(size) || size <= 0) { size = 1; }
            var ox = parseFloat(r.ox);
            if (!isFinite(ox)) { ox = 0; }
            var oy = parseFloat(r.oy);
            if (!isFinite(oy)) { oy = 0; }
            // Spec 040 (A1): `min: 0` es valido (campo opcional). Antes `|| 1` y el
            // `Math.max(1, ...)` lo subian a 1. Va en LOS DOS normalizadores
            // (este y `CargadorPMU.normalizarRanuras`): la puerta anti-divergencia
            // compara los resultados.
            var min = parseInt(r.min, 10);
            if (!isFinite(min) || min < 0) { min = 1; }
            var max = Math.max(min, parseInt(r.max, 10) || 1);
            var fondo = (typeof r.fondo === 'string' && r.fondo.trim() !== '')
                ? r.fondo.trim() : 'auto';
            // Spec 027 (D1/D6): la politica de transparencia la declara el campo
            // (`transp: 'si' | 'no'`); `''` = ausente = la decide el comprador.
            // OJO: si este normalizador no la devuelve, `CargadorPMU` la recibe
            // vacia y la politica del campo se pierde en la ficha.
            var transp = (r.transp === 'si') ? 'si' : ((r.transp === 'no') ? 'no' : '');
            // Spec 035 (D1): el grupo del hueco viaja en la receta (`gid`) para que
            // el servidor componga sin adivinar. Sin grupo asociado va vacio y la
            // receta no valida (el servidor rechaza con causa, no compone a ciegas).
            var gidRanura = '';
            if (defCampo && defCampo.grupo_gid) {
                gidRanura = String(defCampo.grupo_gid).toUpperCase();
                if (!/^[0-9A-F]{6}$/.test(gidRanura)) { gidRanura = ''; }
            }
            // Relleno IA (inpainting): opt-in del campo (defCampo) o de la ranura.
            var rellenoIa = !!(r.rellenoIa || (defCampo && defCampo.relleno_ia));
            var iaMotor = String(r.iaMotor || (defCampo && defCampo.ia_motor) || 'mat').toLowerCase();
            if (iaMotor !== 'lama' && iaMotor !== 'mat') { iaMotor = 'mat'; }
            return {
                etiqueta: r.etiqueta || '',
                w: w, h: h, forma: forma,
                min: min,
                max: max,
                phsize: phsize,
                gid: gidRanura,
                r: r.r ? 1 : 0,
                size: size,
                ox: ox,
                oy: oy,
                fondo: fondo,
                transp: transp,
                rellenoIa: rellenoIa,
                iaMotor: iaMotor,
                aviso: aviso
            };
        },
        /**
         * Sustituye [campoN] por el valor del campo. Con `idx`, los valores
         * array entregan su elemento i-esimo (loop por instancia, T014b).
         *
         * `avisos` (opcional, spec 015 T017/FR-006): un `valor` que sea objeto
         * NUNCA se convierte en "[object Object]": se omite del texto y se avisa.
         */
        resolverPlantilla: function (plantilla, valores, idx, avisos) {
            return String(plantilla || '').replace(/\[campo(\d+)\]/g, function (_, n) {
                var id = parseInt(n, 10);
                var par = (valores || {})[String(id)] || (valores || {})[id];
                var v = par && Object.prototype.hasOwnProperty.call(par, 'valor') ? par.valor : '';
                if (Object.prototype.toString.call(v) === '[object Array]') {
                    var i = parseInt(idx, 10);
                    v = isNaN(i) ? '' : (v[i] === undefined || v[i] === null ? '' : v[i]);
                }
                // FR-006 (spec 015, T017): el valor de un campo es SIEMPRE string.
                // Un objeto (p.ej. un `opciones` mal cableado en `value`) se omite
                // y se avisa; jamas se imprime "[object Object]" en el PDF.
                if (v !== null && typeof v === 'object') {
                    if (avisos) {
                        avisos.push('El campo [campo' + id + '] devolvio un objeto y no texto'
                            + '; se deja vacio (si es un estilo, va en Avanzado -> referencias).');
                    }
                    return '';
                }
                return String(v === null || v === undefined ? '' : v);
            });
        },

        /** Ids [campoN] referenciados por la plantilla (unicos, ordenados). */
        camposDe: function (plantilla) {
            var ids = [];
            String(plantilla || '').replace(/\[campo(\d+)\]/g, function (_, n) {
                var id = parseInt(n, 10);
                if (ids.indexOf(id) === -1) { ids.push(id); }
                return _;
            });
            return ids;
        },

        /**
         * Concilia un grupo con los valores del comprador (T014b).
         *
         * **NUNCA BLOQUEA** (D17/D18/D19; antes frenaba la compra):
         * - con `repetir`, el indice CICLA modulo el largo del array: 4 valores en
         *   8 instancias -> 1,2,3,4,1,2,3,4; y 1 solo valor -> el mismo en las 8.
         * - sin `repetir`, los N valores van a las primeras N instancias y las
         *   sobrantes quedan VACIAS (el hueco conserva su transparencia).
         * En los dos casos sale un informe en `nota`, pero no es un error ni un
         * aviso que frene la compra.
         *
         * @returns {{textos:string[], nota:string}}
         */
        conciliarGrupo: function (grupo, valores) {
            var g = grupo || {};
            var M = parseInt(g.cont, 10) || 1;
            var ids = this.camposDe(g.value);
            var arrays = [];
            ids.forEach(function (id) {
                var par = (valores || {})[String(id)] || (valores || {})[id];
                var v = par && Object.prototype.hasOwnProperty.call(par, 'valor') ? par.valor : null;
                if (Object.prototype.toString.call(v) === '[object Array]') { arrays.push(v); }
            });
            var i, idx, textos;
            // Avisos de resolverPlantilla (spec 015 T017): viajan en `nota`,
            // que el llamador ya pinta en la ficha sin bloquear nada.
            var avisos = [];
            // Sin ningun campo que publique una lista: un solo valor, repetido.
            if (!arrays.length) {
                var uno = this.resolverPlantilla(g.value, valores, undefined, avisos);
                textos = [];
                for (i = 0; i < M; i++) { textos.push(uno); }
                return { textos: textos, nota: avisos.join(' ') };
            }
            var N = 1;
            arrays.forEach(function (a) { if (a.length > N) { N = a.length; } });
            textos = [];
            for (i = 0; i < M; i++) {
                idx = g.repetir ? (i % N) : i;   // cicla / primera foto por instancia
                textos.push(idx < N ? this.resolverPlantilla(g.value, valores, idx, avisos) : '');
            }
            // Informe (no error): cuantas instancias quedaron sin valor.
            var sinValor = 0;
            for (i = 0; i < textos.length; i++) { if (textos[i] === '' || textos[i] === null) { sinValor++; } }
            return {
                textos: textos,
                nota: (avisos.length ? avisos.join(' ') + ' ' : '')
                    + (sinValor > 0 ? 'Quedan ' + sinValor + ' espacio(s) sin completar.' : '')
            };
        },

        /** Hash de regeneracion (contrato sesion-item.md): valor|preset|settings|WxH.
         *  Con `ovClave` (overrides resueltos, spec 015 T016/FR-005) se agrega
         *  `|{json}` al final: SIN overrides la cadena queda IDENTICA a la del
         *  contrato viejo (compatibilidad con los pools ya generados). El
         *  servidor arma la misma cadena en `hash_pool()`. */
        hashRender: function (valor, preset, settings, w, h, ovClave) {
            var base = String(valor) + '|' + String(preset || '') + '|' + String(settings || '') + '|' +
                parseInt(w, 10) + 'x' + parseInt(h, 10);
            var clave = ovClave === undefined || ovClave === null ? '' : String(ovClave);
            return clave === '' ? base : base + '|' + clave;
        },

        /**
         * Cola de promesas por clave (logica pura, testeable en Node).
         * Serializa tareas de la MISMA clave: la tarea N+1 espera a la N. Un
         * fallo no mata la cola (la cadena sigue viva). RC4.6.11: la usan las
         * subidas del pool por grupo — antes el `limpiar` de una corrida podia
         * ejecutarse DESPUES de subidas del mismo grupo (rafaga en paralelo) y
         * borrarlas, dejando el pool sin filas y la capa del mockup gris.
         *
         * @param {Object} colas Mapa clave -> Promise (estado de la cola).
         * @param {string} clave Identidad de la cola (p. ej. pdf|gid).
         * @param {Function} fn Tarea que devuelve una promesa.
         * @returns {Promise} La tarea encolada (rechaza igual que fn).
         */
        /**
         * Spec 036 (T020/D9): marca de version de un SLOT (`pdf|gid|indice`).
         * Cada llamada sube la generacion: la ultima que se encola es la vigente
         * y las anteriores se descartan sin gastar red.
         * @returns {number} la version otorgada a esta subida.
         */
        marcaSlot: function (mapa, clave) {
            var m = mapa || {};
            m[clave] = (parseInt(m[clave], 10) || 0) + 1;
            return m[clave];
        },

        /** true si `marca` sigue siendo la version vigente del slot. */
        slotVigente: function (mapa, clave, marca) {
            return (parseInt((mapa || {})[clave], 10) || 0) === (parseInt(marca, 10) || 0);
        },

        enCola: function (colas, clave, fn) {
            var mapa = colas || {};
            var anterior = mapa[clave] || Promise.resolve();
            var tarea = anterior.then(fn);
            mapa[clave] = tarea.catch(function () { return null; });
            return tarea;
        },

        /**
         * Fusion profundo (mismo comportamiento que mergeDeep del modulo
         * TextMuy, api.js; copia propia: D8 prohibe tocar modules/textmuy/).
         */
        mergeDeep: function (dest, fuente) {
            if (!fuente || typeof fuente !== 'object') { return dest; }
            Object.keys(fuente).forEach(function (k) {
                var v = fuente[k];
                if (v && typeof v === 'object' && Object.prototype.toString.call(v) !== '[object Array]') {
                    if (!dest[k] || typeof dest[k] !== 'object'
                        || Object.prototype.toString.call(dest[k]) === '[object Array]') {
                        dest[k] = {};
                    }
                    PURO.mergeDeep(dest[k], v);
                } else {
                    dest[k] = v;
                }
            });
            return dest;
        },

        /**
         * Resuelve `settings` del grupo (spec 015, T013): D2 - es SOLO una
         * lista de referencias `[campoN]`; cada referencia aporta el `valor`
         * de su campo (un JSON.stringify de overrides, D4) y los objetos se
         * fusionan EN ORDEN con mergeDeep, el ultimo pisa (D3/FR-002).
         *
         * Tolerancia:
         * - FR-001: texto literal en `settings` se descarta, con aviso.
         * - FR-004 (T015): un `valor` que no parsea se descarta SOLO ese,
         *   con aviso; el resto sigue. NUNCA lanza excepcion.
         *
         * @returns {{overrides:?Object, clave:string, avisos:string[]}}
         *   `clave` es el JSON del objeto fusionado (o '' si no hay): es lo
         *   que entra al hash del pool (FR-005) y viaja al servidor.
         */
        resolverOverrides: function (settings, valores) {
            var avisos = [];
            var texto = String(settings || '');
            var acumulado = {};
            var hay = false;
            // FR-001: lo que no es referencia no tiene nada que hacer aca.
            var resto = texto.replace(/\[campo\d+\]/g, '');
            if (resto.replace(/\s+/g, '') !== '') {
                avisos.push('En Avanzado (settings) solo se admiten referencias [campoN]:'
                    + ' el texto que sobra se ignora.');
            }
            this.camposDe(texto).forEach(function (id) {
                var par = (valores || {})[String(id)] || (valores || {})[id];
                if (!par) {
                    avisos.push('La referencia [campo' + id + '] no tiene campo en el panel; se ignora.');
                    return;
                }
                var v = Object.prototype.hasOwnProperty.call(par, 'valor') ? par.valor : '';
                var obj = null;
                try {
                    obj = JSON.parse(String(v));
                } catch (e) {
                    obj = null;
                }
                // FR-004 (T015): JSON invalido o no-objeto -> se descarta SOLO
                // ese override, con aviso. El preset del hueco hace el resto.
                if (obj === null || typeof obj !== 'object'
                    || Object.prototype.toString.call(obj) === '[object Array]') {
                    avisos.push('El campo [campo' + id + '] no trae un JSON de overrides valido;'
                        + ' se ignora (se usa el estilo del preset).');
                    return;
                }
                this.mergeDeep(acumulado, obj);
                hay = true;
            }, this);
            return {
                overrides: hay ? acumulado : null,
                clave: hay ? JSON.stringify(acumulado) : '',
                avisos: avisos
            };
        },

        /* ============ Spec 005: validez de asociacion PDFxproducto ============ */

        /** Contexto de la expresion (contracts/validez.md): helpers del admin. */
        helpers: {
            trim: function (x) { return x === undefined || x === null ? '' : String(x).trim(); },
            incluye: function (x, sub) {
                if (Object.prototype.toString.call(x) === '[object Array]') { return x.indexOf(sub) !== -1; }
                return String(x === undefined || x === null ? '' : x).indexOf(String(sub)) !== -1;
            },
            regex: function (x, patron) {
                try {
                    return new RegExp(patron).test(String(x === undefined || x === null ? '' : x));
                } catch (e) {
                    return false;
                }
            },
            vacio: function (x) {
                if (x === undefined || x === null) { return true; }
                if (Object.prototype.toString.call(x) === '[object Array]') { return x.length === 0; }
                return String(x).trim() === '';
            },
            len: function (x) {
                if (Object.prototype.toString.call(x) === '[object Array]') { return x.length; }
                return x === undefined || x === null ? 0 : String(x).length;
            }
        },

        /**
         * Compila la expresion `validez` (T006): `campoN` = valor de SISTEMA del
         * campo (undefined si no existe: se inyecta igual como parametro). Vacia
         * = sin expresion; una que no compila = `ok:false` (el spec manda `true`
         * + aviso, nunca romper la ficha).
         */
        compilarValidez: function (expr) {
            var texto = String(expr === undefined || expr === null ? '' : expr).trim();
            if (texto === '') {
                return { ok: true, fn: null, vacia: true, ids: [] };
            }
            var ids = [];
            var re = /campo(\d+)/g;
            var m;
            while ((m = re.exec(texto)) !== null) {
                var id = parseInt(m[1], 10);
                if (ids.indexOf(id) === -1) { ids.push(id); }
            }
            var nombres = ids.map(function (i) { return 'campo' + i; });
            nombres.push('trim', 'incluye', 'regex', 'vacio', 'len');
            try {
                // Mismo sandbox que el `script` de un campo (new Function).
                var fn = new Function(nombres.join(','), 'return (' + texto + ');');
                return { ok: true, fn: fn, vacia: false, ids: ids };
            } catch (e) {
                return { ok: false, error: String((e && e.message) || e), vacia: false, ids: ids };
            }
        },

        /**
         * Evalua una validez compilada con los valores actuales. Sin expresion,
         * o con una que no compila, o con un error de ejecucion => `true`
         * (nunca rompe la ficha; el aviso va por consola en modo admin).
         */
        evaluarValidez: function (compilada, valores) {
            if (!compilada || !compilada.fn) { return true; }
            var h = this.helpers;
            var args = (compilada.ids || []).map(function (id) {
                var par = (valores || {})[String(id)] || (valores || {})[id];
                if (par && Object.prototype.hasOwnProperty.call(par, 'valor')) {
                    var v = par.valor;
                    return v === null || v === undefined ? undefined : v;
                }
                return undefined;
            });
            args.push(h.trim, h.incluye, h.regex, h.vacio, h.len);
            try {
                return !!compilada.fn.apply(null, args);
            } catch (e) {
                return true;
            }
        },

        /**
         * Filtra las asociaciones del producto (T007/T008): elegibles, primer
         * `mensaje_html` de las fallidas, bloqueo. Orden determinista = el de
         * `pdfs` (alfabetico por PDF, el mismo de la consola). 0 elegibles
         * SIEMPRE bloquea (FR-4.2); `bloquear` solo con validez (D6).
         */
        filtrarPdfs: function (pdfs, valores) {
            var self = this;
            var elegibles = [];
            var fallidas = [];
            var mensaje = '';
            (pdfs || []).forEach(function (p) {
                var comp = self.compilarValidez(p && p.validez);
                var ok = self.evaluarValidez(comp, valores);
                if (ok) {
                    elegibles.push(p);
                    return;
                }
                fallidas.push({ asoc: p, compilada: comp });
                if (!mensaje && p && p.mensaje_html) { mensaje = String(p.mensaje_html); }
            });
            var bloqueo = false;
            fallidas.forEach(function (f) {
                if (f.asoc && f.asoc.bloquear) { bloqueo = true; }
            });
            return {
                elegibles: elegibles,
                fallidas: fallidas,
                mensaje: mensaje,
                bloqueo: bloqueo || elegibles.length === 0
            };
        },

        /**
         * Spec 035 (D11/§3.5): una vista es OBLIGATORIA si su PDF no es
         * `preview_omisible`. Una vista `fallida` (podada) nunca lo es: no se puede
         * exigir ver algo que la galeria ya quito.
         */
        vistaObligatoria: function (v) {
            if (!v || v.fallida) {
                return false;
            }
            return !(v.pdfDatos && v.pdfDatos.preview_omisible);
        },

        /**
         * Spec 035 (§3.5): ORDEN de la galeria. Las obligatorias van PRIMERO — son
         * las que bloquean la compra, y dejarlas al final obligaria a recorrer las
         * que no exigen nada. Orden estable: dentro de cada grupo se respeta el
         * orden original (el del PDF).
         */
        ordenarVistas: function (vistas) {
            return (vistas || []).slice()
                .map(function (v, i) {
                    return { v: v, i: i, p: PURO.vistaObligatoria(v) ? 0 : 1 };
                })
                .sort(function (a, b) {
                    return (a.p - b.p) || (a.i - b.i);
                })
                .map(function (x) { return x.v; });
        },

        /**
         * Clave de la marca de visto (`mockup_id`). Sin id la vista es TRANSITORIA:
         * se puede ver pero no persistir ni reconciliar.
         */
        claveVisto: function (v) {
            if (!v || !v.mockup || v.mockup.id === undefined || v.mockup.id === null) {
                return '';
            }
            return String(v.mockup.id);
        },

        /** Marca una vista como vista. Devuelve un mapa NUEVO (sin mutar el de entrada). */
        marcarVisto: function (visto, clave) {
            var out = {};
            var src = visto || {};
            Object.keys(src).forEach(function (k) {
                if (src[k]) { out[k] = true; }
            });
            if (clave !== undefined && clave !== null && String(clave) !== '') {
                out[String(clave)] = true;
            }
            return out;
        },

        /**
         * Spec 035 (§3.5): obligatorias que FALTAN ver. Es lo unico que bloquea el
         * add-to-cart por vistas: las omisibles y las `fallida` no cuentan.
         */
        faltanVistas: function (vistas, visto) {
            var n = 0;
            var marcas = visto || {};
            (vistas || []).forEach(function (v) {
                if (!PURO.vistaObligatoria(v)) { return; }
                var k = PURO.claveVisto(v);
                if (k === '' || !marcas[k]) { n++; }
            });
            return n;
        },

        /**
         * Reconciliacion al montar: lo que el localStorage recuerda MAS lo que el
         * SERVIDOR confirmo al congelar. La union gana, asi el item que cambio de
         * clave (`draft-{uuid}` -> `cart_item_key`) no vuelve a exigir lo ya visto.
         */
        reconciliarVistos: function (visto, publicados) {
            var out = PURO.marcarVisto(visto, null);
            (publicados || []).forEach(function (k) {
                if (k !== undefined && k !== null && String(k) !== '') {
                    out[String(k)] = true;
                }
            });
            return out;
        },

        /**
         * Spec 036 (T006/R9): el UNICO predicado de "listo" de la ficha. Lo
         * consumen el auto-montaje (D3/D4) y el gate del boton (D8/D9):
         *   - `faltanFotos`: suma de los huecos sin completar (el `min` de las
         *     ranuras, spec 022);
         *   - `subidas`: cuantos archivos quedan en la cola (0 = todo subido);
         *   - `validez`: false SOLO si la validez (spec 005) rechaza la compra.
         * Un campo OPCIONAL vacio no impide montar; un error de validez si.
         */
        estaCompleto: function (estado) {
            var e = estado || {};
            if ((parseInt(e.faltanFotos, 10) || 0) > 0) { return false; }
            if ((parseInt(e.subidas, 10) || 0) > 0) { return false; }
            return e.validez !== false;
        },

        /**
         * Spec 012 (fix): reparte una lista PLANA de ids entre las RANURAS. El
         * cargador GUARDA plano (`idsPlanos`) y al restaurar espera `[[id]]`: sin
         * esta conversion la foto guardada no volvia al re-editar desde el carrito.
         */
        repartirPorRanura: repartirPorRanura,

        /**
         * #3 (fix 2026-11-24): envuelve una promesa con un LIMITE de tiempo. Si no
         * resuelve ni rechaza en `ms`, aborta (`abortar`, opcional) y rechaza con
         * `mensaje`. Sin esto, una red colgada dejaba el fetch de la subida sin
         * resolver -> la cola no vaciaba -> `bloqueos.subidas = true` (boton de
         * comprar trabado) sin ningun aviso. Puro y testeable en Node (sin DOM).
         */
        peticionConLimite: function (promesa, ms, abortar, mensaje) {
            return new Promise(function (resolve, reject) {
                var hecho = false;
                var temporizador = setTimeout(function () {
                    if (hecho) { return; }
                    hecho = true;
                    try { if (typeof abortar === 'function') { abortar(); } } catch (e) { /* nada */ }
                    reject(new Error(mensaje || 'La operacion tardo demasiado (timeout).'));
                }, ms);
                Promise.resolve(promesa).then(function (v) {
                    if (hecho) { return; }
                    hecho = true;
                    clearTimeout(temporizador);
                    resolve(v);
                }, function (e) {
                    if (hecho) { return; }
                    hecho = true;
                    clearTimeout(temporizador);
                    reject(e);
                });
            });
        }
    };

    // Node (tests/conciliacion.js): exporta SOLO la logica pura, sin DOM.
    if (typeof module !== 'undefined' && module.exports) {
        module.exports = PURO;
        return;
    }
    /* ==================== Navegador: ficha y vista previa ==================== */

    var cfg = global.PMU_TIENDA || {};

    /* ==================== Spec 035 (§3.5): marca de "visto" ==================== */

    /** Clave de localStorage de la marca de visto (una entrada por item). */
    var CLAVE_VISTAS = 'pmu_vistas_v1';

    /**
     * Spec 035 (§3.5): marcas guardadas de un item. Sin localStorage (modo
     * privado) devuelve vacio y la marca vive solo en memoria: la compra NUNCA se
     * traba por eso.
     */
    function leerVistos(itemKey) {
        var clave = String(itemKey || '');
        if (clave === '') { return {}; }
        try {
            var todo = JSON.parse(global.localStorage.getItem(CLAVE_VISTAS) || '{}');
            var lista = (todo && todo[clave]) || [];
            var mapa = {};
            (Object.prototype.toString.call(lista) === '[object Array]' ? lista : []).forEach(function (k) {
                mapa[String(k)] = true;
            });
            return mapa;
        } catch (e) {
            return {};
        }
    }

    function guardarVistos(itemKey, mapa) {
        var clave = String(itemKey || '');
        if (clave === '') { return; }
        try {
            var todo = JSON.parse(global.localStorage.getItem(CLAVE_VISTAS) || '{}');
            if (!todo || typeof todo !== 'object') { todo = {}; }
            todo[clave] = Object.keys(mapa || {});
            global.localStorage.setItem(CLAVE_VISTAS, JSON.stringify(todo));
        } catch (e) { /* cuota o modo privado: la marca no persiste, no bloquea */ }
    }

    /**
     * Spec 035 (D11): leyenda "Revisa la vista previa" + estado del add-to-cart.
     * UN solo lugar decide las dos cosas, para que no puedan divergir. La galeria
     * se pasa explicita porque la PRIMERA `mostrar()` corre antes de que
     * `galeriaActual` quede asignada.
     */
    function refrescarVistas(galeria) {
        var g = galeria || galeriaActual;
        var faltan = (g && g.vistas) ? PURO.faltanVistas(g.vistas, g.visto) : 0;
        var panel = raiz();
        var leyenda = panel ? panel.querySelector('.pmu-gal-revisar') : null;
        if (leyenda) {
            leyenda.style.display = faltan > 0 ? 'block' : 'none';
        }
        bloquearCarrito(faltan > 0);
    }

    /**
     * Spec 035 (§3.5): ids de las vistas OBLIGATORIAS que el comprador ya vio.
     * Viaja con el add-to-cart: el servidor lo guarda al congelar y lo republica en
     * la ficha, asi el item que cambia de clave no vuelve a exigirlas.
     */
    function vistosActuales() {
        var g = galeriaActual;
        if (!g || !g.visto) { return []; }
        var out = [];
        (g.vistas || []).forEach(function (v) {
            if (!PURO.vistaObligatoria(v)) { return; }
            var k = PURO.claveVisto(v);
            if (k !== '' && g.visto[k]) { out.push(k); }
        });
        return out;
    }
    var renderCorePromesa = null;
    var ficha = null;
    var galeriaActual = null;
    var filtroActual = null;
    var bloqueos = { vistas: false, validez: false, minimos: false, subidas: false };
    // Spec 046 (U1): los avisos de faltantes arrancan ocultos; se abren al comprar.
    var avisosActivos = false;
    // Spec 046 (U1): cargadores montados (para abrirles el aviso al comprar).
    var cargadores = [];
    // Spec 022: el `min` de las ranuras bloquea la compra. `minimos` es lo que
    // el navegador DECLARA al servidor ({campo: total exigido}) y `faltanFoto`
    // lo que falta ahora mismo por campo ({campo: N}).
    var minimos = {};
    var faltanFoto = {};
    // Cola del pool por grupo (clave pdf|gid): serializa limpiar+subidas de un
    // mismo grupo entre instancias Y entre vistas (RC4.6.11). La carrera
    // anterior dejaba el pool sin filas y la capa del mockup gris.
    var colasPool = {};
    // Spec 036 (T019/T020, D9): "la ULTIMA version manda" por CREACION
    // (`pdf|gid|indice`) y dedupe por CONTENIDO (el hash del render). Re-renderizar
    // el mismo hueco no vuelve a subir ni lo viejo ni lo que ya subio.
    var colasSlot = {};
    var generacionSlot = {};
    var subidasPorHash = {};
    // Spec 036 (T022/D8): subidas del POOL en vuelo. El gate del boton mira TODA
    // la cola: fotos (`PMU_FICHA.subidas`) + textos (este contador).
    var poolEnVuelo = 0;
    /** Subidas en vuelo de toda la ficha (fotos + creaciones del pool). */
    function subidasPendientes() {
        var n = poolEnVuelo;
        try {
            if (global.PMU_FICHA && global.PMU_FICHA.subidas
                && typeof global.PMU_FICHA.subidas.pendientes === 'function') {
                n += parseInt(global.PMU_FICHA.subidas.pendientes(), 10) || 0;
            }
        } catch (e) { /* sin cola de fotos: se cuenta lo del pool */ }
        return n;
    }

    function raiz() {
        return document.querySelector('[data-pmu-panel]') || null;
    }

    /* ============ Montaje de campos (spec 012, T010) ============
     `PMUCampo.montar()` vive en assets/campo-montar.js y lo comparte con el
     preview de la consola: el admin ve exactamente lo que vera el comprador.
     Las reglas de salida estan en contracts/campos.md ("Reglas de salida"). */
    function montarCampos(raizEl, campos, inicial) {
        var estado = {};
        if (typeof window.PMUCampo !== 'undefined' && window.PMUCampo.montar) {
            estado = window.PMUCampo.montar(raizEl, campos, inicial);
        } else {
            // Sin el modulo compartido (no deberia pasar): aviso y no se monta nada.
            if (typeof console !== 'undefined' && console.warn) {
                console.warn('PMU: falta campo-montar.js; los campos no se montan.');
            }
        }
        // Spec 020 (D4): el cargador vive SOLO en el `campo.js` del campo (spec 018):
        // no hay camino legacy que montar desde aca.
        return estado;
    }

    /**
     * Sube una foto del comprador al item de su sesion (spec 012, T024/T022).
     * El item puede no existir todavia (la subida va ANTES de la vista previa,
     * D7): si no hay, el servidor crea un borrador y lo devuelve, y el cliente
     * lo guarda para que la vista previa lo reusa en vez de abrir otro.
     */
    var colaUpload = null;

    /**
     * Cola UNICA de subidas del comprador (spec 035, T013): a lo sumo 2 en vuelo
     * y 2 reintentos con backoff (1 s y 3 s). Sin la biblioteca de fotos degrada
     * a ejecucion directa (nunca se pierde la subida).
     */
    function colaDeSubidas() {
        if (colaUpload) { return colaUpload; }
        var crear = (global.PMUFotos && typeof global.PMUFotos.crearCola === 'function')
            ? global.PMUFotos.crearCola : null;
        if (crear) {
            colaUpload = crear({
                max: 2,
                // Sin clave de dedupe: cada subida es una foto distinta. El dedupe
                // por sha llega con la subida al ELEGIR (D2), que aun no esta cableada.
                clave: function () { return ''; },
                subir: function (t) {
                    // Spec 036 (T022): el boton se bloquea al arrancar la cola y se
                    // libera solo cuando NO queda ninguna subida (fotos o textos).
                    refrescarCarrito();
                    var fin = function () { refrescarCarrito(); agendarMontaje(); };
                    return subirFotoCrudo(t.blob, t.campo, t.onItem, t.ctx).then(function (r) {
                        fin();
                        return r;
                    }, function (e) { fin(); throw e; });
                }
            });
        } else {
            colaUpload = {
                encolar: function (t) { return subirFotoCrudo(t.blob, t.campo, t.onItem, t.ctx); },
                vaciar: function () { return Promise.resolve(); },
                pendientes: function () { return 0; }
            };
        }
        return colaUpload;
    }

    /**
     * Sube la foto al item (spec 035, T014/D2): viaja el ORIGINAL —ya acotado por
     * el selector— y la receta del recorte, no la composicion. Pasa por la cola
     * compartida; el selector espera su promesa, asi que la UX no cambia.
     */
    function subirFoto(blob, campo, onItem, ctx) {
        return colaDeSubidas().encolar({ blob: blob, campo: campo, onItem: onItem, ctx: ctx });
    }

    /** Subida cruda (un POST). La cola decide cuando se llama. */
    function subirFotoCrudo(blob, campo, onItem, ctx) {
        var ses = (global.PMU_API && global.PMU_API.sesion) || {};
        var fd = new FormData();
        fd.append('action', 'personalizador_pdf_subida');
        fd.append('_wpnonce', cfg.nonceVistaPrevia || '');
        fd.append('sid', ses.sid || '');
        fd.append('item_key', ses.item_key || '');
        fd.append('pdf', (global.PMU_FICHA && global.PMU_FICHA.pdf) || '');
        // Spec 026 (D2/D10): el nombre refleja el tipo REAL del blob (no un
        // '.png' fijo). El servidor deducira el formato por la FIRMA de los
        // bytes de todas formas: esto es solo coherencia del form.
        var extSubida = (blob && blob.size >= 12 && blob.type === 'image/webp') ? 'webp' : 'png';
        fd.append('imagen', blob, 'campo-' + campo + '.' + extSubida);
        // Spec 030 (D8): la RECETA de la composicion viaja CON la subida: el servidor la
        // estampa en la fila y despues `Elegir` puede reconocerla (si no, `recetas: []`).
        fd.append('params', JSON.stringify((ctx && ctx.params) || {}));
        // Spec 039 (D6): `madre_origen` se retiro con las "familias" (el servidor
        // deduplica por `sha`, D24 de la 035).
        return postAjax(fd).then(function (json) {
            if (!json || !json.success) {
                throw new Error((json && json.data) || 'motor:subida:falla');
            }
            if (json.data && json.data.item_key) {
                global.PMU_API = global.PMU_API || {};
                global.PMU_API.sesion = { sid: json.data.sid, item_key: json.data.item_key };
                if (typeof onItem === 'function') { onItem(global.PMU_API.sesion); }
            }
            return json.data;
        });
    }

    /**
     * Spec 012 (fix): reparte una lista PLANA de ids entre las RANURAS, respetando
     * el `max` de cada una. Si ya viene por ranura (cada entrada una lista) se
     * devuelve tal cual.
     *
     * Hace falta porque las dos puntas NO hablaban el mismo idioma: el cargador
     * GUARDA plano (`CargadorPMU.ids()` -> `idsPlanos`) y al restaurar esperaba
     * `[[id]]`. Con `'id'` en vez de `['id']` el `Array.isArray` daba falso y la
     * foto guardada NUNCA se restauraba: al re-editar desde el carrito el cargador
     * arrancaba vacio y el `min` volvia a bloquear la compra.
     */
    function repartirPorRanura(ids, ranuras) {
        if (!Array.isArray(ids)) { return null; }
        if (ids.some(function (x) { return Array.isArray(x); })) { return ids; }
        var out = [];
        var resto = ids.slice();
        (ranuras || []).forEach(function (r) {
            var max = Math.max(1, parseInt(r && r.max, 10) || 1);
            out.push(resto.splice(0, max));
        });
        return out;
    }

    /**
     * Spec 016 (FR-017): normaliza el valor guardado de un campo con cargador
     * a una lista de ids (array plano, string unico o JSON de ids).
     */
    function idsDe(v) {
        var lista = null;
        if (Array.isArray(v)) {
            lista = v;
        } else if (typeof v === 'string' && v.trim() !== '') {
            var s = v.trim();
            if (s.charAt(0) === '[') {
                try { lista = JSON.parse(s); } catch (e) { lista = null; }
            } else {
                lista = [s];
            }
        }
        if (!Array.isArray(lista)) { return null; }
        return lista.map(function (x) { return String(x); }).filter(function (x) {
            return x !== '';
        });
    }

    /**
     * El cargador legacy (`datos.json:cargador`) se elimino (spec 020 D4): ahora
     * cada campo monta el suyo desde su `campo.js` con `PMU_API.montarCargador`.
     */


    /** Carga perezosa del render-core (contrato AGENTS 2.1; igual que admin.js). */
    function renderCore() {
        if (renderCorePromesa) { return renderCorePromesa; }
        renderCorePromesa = new Promise(function (resolve, reject) {
            if (!cfg.renderCoreUrl) { reject(new Error('Render core no disponible.')); return; }
            var iframe = document.createElement('iframe');
            iframe.src = cfg.renderCoreUrl +
                (cfg.renderCoreUrl.indexOf('?') === -1 ? '?' : '&') +
                'v=' + encodeURIComponent(String(cfg.version || '1'));
            iframe.title = 'Motor de render TextMuy';
            iframe.setAttribute('aria-hidden', 'true');
            iframe.tabIndex = -1;
            iframe.style.cssText = 'position:fixed;left:-9999px;top:0;width:1px;height:1px;opacity:0;border:0;';

            // HANDSHAKE DEL PUENTE: el iframe confirma con 'textmuy-bridge-ok' que YA
            // aplico el puente. Sin esa espera hay una carrera: el postMessage del
            // puente se entrega como TAREA, pero resolve() dispara el .then() como
            // MICROTAREA, asi que la PRIMERA vista previa del comprador arrancaba con
            // bridge=null y fallaba con "presets:sin_puente".
            var apiLista = false;
            // Sin puente configurado no hay nada que confirmar: se resuelve igual.
            var puenteConfirmado = !cfg.puente;
            var resueltos = false;
            var fallback = null;
            var intentos = 0;

            function resolverSiListo() {
                if (resueltos || !apiLista || !puenteConfirmado) { return; }
                resueltos = true;
                resolve(iframe.contentWindow);
            }
            /**
             * Red de seguridad: si la API esta lista pero el ack no llega (modulo
             * viejo en cache, sin la confirmacion), no dejamos la promesa colgada.
             */
            function programarFallback() {
                if (fallback || resueltos) { return; }
                fallback = setTimeout(function () {
                    puenteConfirmado = true;
                    resolverSiListo();
                }, 3000);
            }
            iframe.addEventListener('load', function () {
                enviarPuente();
                (function sondeo() {
                    var w = iframe.contentWindow;
                    if (w && w.RenderCore && w.TextMuyAPI && typeof w.TextMuyAPI.renderBatch === 'function') {
                        enviarPuente(); // garantia extra: el modulo pudo anunciarse antes
                        apiLista = true;
                        programarFallback();
                        resolverSiListo();
                    } else if (++intentos < 100) {
                        setTimeout(sondeo, 100);
                    } else {
                        reject(new Error('El motor de render TextMuy no termino de cargar.'));
                    }
                })();
            });
            iframe.addEventListener('error', function () {
                reject(new Error('No se pudo cargar el motor de render TextMuy.'));
            });
            function enviarPuente() {
                if (!cfg.puente) { return; }
                try {
                    iframe.contentWindow.postMessage({ type: 'textmuy-bridge', bridge: cfg.puente }, window.location.origin);
                } catch (e) { /* el iframe puede no estar listo aun */ }
            }
            window.addEventListener('message', function (ev) {
                if (!ev || ev.source !== iframe.contentWindow || !ev.data) { return; }
                if (ev.data.type === 'textmuy-ready') {
                    enviarPuente();
                } else if (ev.data.type === 'textmuy-bridge-ok') {
                    puenteConfirmado = true;
                    resolverSiListo();
                }
            });
            document.body.appendChild(iframe);
        });
        return renderCorePromesa;
    }

    /** POST al admin-ajax (FormData) con respuesta JSON. */
    function postAjax(datos) {
        // #3 (fix 2026-11-24): la peticion tiene LIMITE de tiempo (AbortController).
        // Sin timeout, una red colgada dejaba el fetch sin resolver y la cola de
        // subida no vaciaba nunca (bloqueos.subidas = true, comprar trabado, sin aviso).
        var ctrl = (typeof global.AbortController === 'function') ? new global.AbortController() : null;
        var opciones = { method: 'POST', body: datos, credentials: 'same-origin' };
        if (ctrl) { opciones.signal = ctrl.signal; }
        var peticion = fetch(cfg.ajaxUrl, opciones).then(function (r) { return r.json(); });
        return PURO.peticionConLimite(peticion, 45000,
            ctrl ? function () { try { ctrl.abort(); } catch (e) { /* nada */ } } : null,
            'La subida tardo demasiado o se cancelo (timeout).');
    }
    /** Sube un PNG del pool (limpiar solo en el primer envio de cada grupo). */
    function subirPool(sid, itemKey, pdf, gid, blob, params, limpiar, tipo) {
        var fd = new FormData();
        fd.append('action', 'personalizador_pdf_pool');
        fd.append('_wpnonce', cfg.nonceVistaPrevia || '');
        fd.append('sid', sid);
        fd.append('item_key', itemKey);
        fd.append('pdf', pdf);
        fd.append('grupo', gid);
        fd.append('valor', params.valor);
        fd.append('preset', params.preset || '');
        fd.append('settings', params.settings || '');
        fd.append('overrides', params.ovClave || '');
        fd.append('w', String(params.w));
        fd.append('h', String(params.h));
        // Spec 029 (D3): POSICION de la instancia (el Motor la usa como orden).
        if (params.indice !== undefined && params.indice !== null) {
            fd.append('indice', String(params.indice));
        }
        if (limpiar) { fd.append('limpiar', '1'); }
        // Spec 026 (D2/D3): el nombre y el flag salen del tipo REAL del blob.
        // El servidor valida por FIRMA de los bytes, asi que el nombre es solo
        // una pista: si el navegador no soporta WebP, viaja `png` y el
        // servidor lo convierte (o lo deja igual, si no hay GD).
        var ext = (tipo === 'webp') ? 'webp' : 'png';
        fd.append('webp', ext === 'webp' ? '1' : '0');
        fd.append('png', blob, gid + '.' + ext);
        return postAjax(fd).then(function (json) {
            if (!json || !json.success) {
                throw new Error((json && json.data) || 'motor:pool:falla');
            }
            return json.data;
        });
    }

    /**
     * Compone un mockup 300x300 con capas img/placeholder.
     *
     * Spec 011 (R1/R13): la composicion la hace `PMUMockup`, la MISMA funcion
     * que usa el editor del admin. Aqui solo se resuelve el recurso de cada
     * capa: los placeholders contra los PNG del pool del item y las imagenes
     * contra el catalogo `mockups`. El encaje sin deformar y los ajustes viven
     * en el nucleo.
     */
    function componerMockup(pdfDatos, mockup, pngsPorGrupo) {
        var canvas = document.createElement('canvas');
        canvas.width = 300;
        canvas.height = 300;
        canvas.className = 'pmu-gal-canvas';
        var ctx = canvas.getContext('2d');
        var datos = pdfDatos || {};
        // Spec 011 (T032): el catalogo `mockups` es la unica fuente de
        // imagenes; `fotos` por PDF se retiro y queda vacio por compatibilidad.
        var fotos = datos.fotos || {};
        var imagenes = datos.imagenes || [];
        var losPngs = pngsPorGrupo || {};

        /**
         * Resuelve el recurso de una capa contra el pool del item.
         * Capa img: foto del PDF (`pdf:{archivo}`) o catalogo (`img:{id}`).
         * Capa placeholder: PNG del pool por grupo e indice de instancia.
         */
        function resolver(capa) {
            if (!capa) { return null; }
            if (capa.tipo === 'img') {
                // Spec 036 (T015/D10): el fondo del cliente es el bitmap APLANADO
                // que ya resolvio el servidor (1 descarga por mockup).
                if (capa.ref === 'aplanado') {
                    return (mockup && mockup.aplanado) ? { url: mockup.aplanado } : null;
                }
                // Enmienda D13: bitmap del frente (marco/decoracion con alfa).
                if (capa.ref === 'frente') {
                    return (mockup && mockup.frente) ? { url: mockup.frente } : null;
                }
                var url = window.PMUMockup.urlDeImagen(capa.ref, {
                    fotos: fotos, imagenes: imagenes
                });
                return url ? { url: url } : null;
            }
            var partes = String(capa.ref || '').split('#');
            var lista = losPngs[partes[0]] || [];
            // El editor numera las instancias desde 1; se acepta el 0 heredado.
            var indice = partes.length > 1 ? (parseInt(partes[1], 10) - 1) : 0;
            var recurso = lista[indice];
            if (recurso === undefined && indice === -1) { recurso = lista[0]; }
            if (typeof recurso === 'string') { return { url: recurso }; }
            if (recurso) { return { url: URL.createObjectURL(recurso) }; }
            return null;
        }

        // Spec 036 (T015/D10 + enmienda 2026-11-03, D12) + D13 (2 planos): con
        // aplanado, la ficha dibuja FONDO (img) -> placeholders (foto del
        // comprador, con su `modo`) -> FRENTE (img con alfa). Asi un PH con
        // `multiply` multiplica contra el fondo y las decoraciones de delante
        // (marco) quedan encima. Sin aplanado se conserva la composicion por
        // capas (mockup aun sin regenerar o no aplaneable: img intercalada /
        // blend delante de un PH).
        var capasMockup = [];
        if (mockup && mockup.aplanado) {
            capasMockup.push({ tipo: 'img', ref: 'aplanado', x: 0, y: 0, w: 300, h: 300, rot: 0 });
            ((mockup.capas) || []).forEach(function (c) {
                if (c && !c.oculta && c.tipo === 'placeholder') { capasMockup.push(c); }
            });
            if (mockup.frente) {
                capasMockup.push({ tipo: 'img', ref: 'frente', x: 0, y: 0, w: 300, h: 300, rot: 0 });
            }
        } else {
            capasMockup = (mockup && mockup.capas) || [];
        }
        return window.PMUMockup.componer(ctx, capasMockup, {
            resolver: resolver,
            contexto: { fotos: fotos, imagenes: imagenes, grupos: datos.grupos || [] },
            // RC4.6.11: la vista del CLIENTE nunca muestra la caja neutra gris
            // de un hueco sin recurso: la imagen que subio se dibuja y, si no
            // hay (o fallo), el hueco queda transparente. La caja neutra sigue
            // disponible para el editor del admin.
            huecosTransparentes: true,
            lienzo: 300
        }).then(function () {
            return canvas;
        });
    }
    /** Aviso por PDF (N != M o fallos): siempre visible y accionable. */
    function mostrarAviso(pdfDatos, texto) {
        var panel = raiz();
        if (!panel) { return; }
        var aviso = panel.querySelector('.pmu-aviso-' + (pdfDatos ? pdfDatos.pdf : 'general'));
        if (!aviso) {
            aviso = document.createElement('p');
            aviso.className = 'pmu-aviso pmu-aviso-' + (pdfDatos ? pdfDatos.pdf : 'general');
            aviso.setAttribute('role', 'alert');
            panel.appendChild(aviso);
        }
        aviso.textContent = texto;
    }

    /** Galeria 300x300 con flechas (T014): placeholders en vivo por vista. */
    function prepararGaleria(vistas, itemKey) {
        var panel = raiz();
        if (!panel) { return null; }
        // Spec 035 (§3.5): las vistas OBLIGATORIAS van primero (son las que
        // bloquean la compra) y la marca de visto arranca del localStorage.
        vistas = PURO.ordenarVistas(vistas || []);
        var claveItem = String(itemKey || '');
        var gal = panel.querySelector('.pmu-galeria');
        if (!gal) {
            gal = document.createElement('div');
            gal.className = 'pmu-galeria';
            panel.appendChild(gal);
        }
        gal.innerHTML = '';
        var contenedor = document.createElement('div');
        contenedor.className = 'pmu-galeria-vista';
        gal.appendChild(contenedor);
        vistas.forEach(function (v) {
            var marco = document.createElement('figure');
            marco.className = 'pmu-gal-item';
            marco.style.display = 'none';
            marco.style.margin = '0';
            var espera = document.createElement('div');
            espera.className = 'pmu-gal-espera';
            espera.style.cssText = 'width:300px;height:300px;display:flex;align-items:center;' +
                'justify-content:center;background:#f5f5f5;border:1px solid #ddd;font-size:14px;';
            espera.textContent = 'Generando vista previa';
            marco.appendChild(espera);
            contenedor.appendChild(marco);
            v.marco = marco;
        });
        // Spec 035 (§3.5): leyenda que acompana al comprador mientras falten
        // obligatorias. Arranca oculta: la enciende `refrescarVistas()`.
        var revisar = document.createElement('div');
        revisar.className = 'pmu-gal-revisar';
        revisar.style.cssText = 'display:none;font-weight:600;font-size:13px;margin:8px 0;';
        revisar.textContent = 'Revisa la vista previa';
        gal.appendChild(revisar);
        var nav = document.createElement('div');
        nav.className = 'pmu-galeria-nav';
        nav.style.cssText = 'display:flex;gap:8px;align-items:center;';
        var prev = document.createElement('button');
        prev.type = 'button';
        prev.className = 'pmu-gal-prev';
        prev.textContent = '\u2039';
        var leyenda = document.createElement('span');
        leyenda.className = 'pmu-gal-indice';
        var next = document.createElement('button');
        next.type = 'button';
        next.className = 'pmu-gal-next';
        next.textContent = '\u203A';
        nav.appendChild(prev);
        nav.appendChild(leyenda);
        nav.appendChild(next);
        gal.appendChild(nav);
        var estado = { vistas: vistas, idx: 0, itemKey: claveItem, visto: {} };
        // Spec 035 (§3.5): lo que el localStorage recuerda MAS lo que el servidor
        // confirmo al congelar (`manifest.mockup_vistas`, si viaja en la ficha).
        var publicados = (global.PMU_FICHA && global.PMU_FICHA.sesion && global.PMU_FICHA.sesion.vistos) || [];
        estado.visto = PURO.reconciliarVistos(leerVistos(claveItem), publicados);
        function mostrar() {
            estado.vistas.forEach(function (v, i) {
                v.marco.style.display = i === estado.idx ? 'block' : 'none';
            });
            leyenda.textContent = (estado.idx + 1) + ' / ' + estado.vistas.length;
            // Spec 035 (D11): MOSTRAR es ver. Se marca la vista que quedo visible
            // (la inicial tambien) y se persiste sin un POST por navegacion.
            var claveV = PURO.claveVisto(estado.vistas[estado.idx]);
            if (claveV !== '') {
                estado.visto = PURO.marcarVisto(estado.visto, claveV);
                guardarVistos(estado.itemKey, estado.visto);
            }
            refrescarVistas(estado);
        }
        prev.addEventListener('click', function () {
            estado.idx = (estado.idx + estado.vistas.length - 1) % estado.vistas.length;
            mostrar();
        });
        next.addEventListener('click', function () {
            estado.idx = (estado.idx + 1) % estado.vistas.length;
            mostrar();
        });
        mostrar();
        /**
         * T021 (tolerancia): quita de la galeria las vistas fallidas (fotografia
         * final, sin marcos de editor); devuelve cuantas quedan visibles.
         */
        estado.podar = function () {
            estado.vistas = estado.vistas.filter(function (v) { return !v.fallida; });
            estado.idx = 0;
            estado.vistas.forEach(function (v) {
                v.marco.style.display = 'none';
            });
            if (!estado.vistas.length) {
                gal.style.display = 'none';
                return 0;
            }
            mostrar();
            refrescarVistas(estado);   // §3.5: podar una `fallida` puede desbloquear
            return estado.vistas.length;
        };
        galeriaActual = estado;
        return estado;
    }

    /* ==================== T015: carrito del comprador ==================== */

    /** Boton "Agregar al carrito" de la ficha Woo (null fuera de Woo). */
    function botonWoo() {
        var form = document.querySelector('form.cart');
        return form ? form.querySelector('.single_add_to_cart_button') : null;
    }

    /** T015: vistas del comprador (true = pendientes hasta la vista previa). */
    function bloquearCarrito(bloquear) {
        bloqueos.vistas = !!bloquear;
        refrescarCarrito();
    }

    /**
     * Spec 036 (T006/R9): el estado REAL de "listo" en la ficha. Los tres insumos
     * ya existen: `faltanFoto` (spec 022), `PMU_FICHA.subidas.pendientes()` (035) y
     * `bloqueos.validez` (005). UN solo lugar lo arma, para que el auto-montaje
     * (D3/D4) y el gate del boton (D8) no puedan divergir.
     */
    function estaCompleto() {
        var faltan = 0;
        Object.keys(faltanFoto).forEach(function (cid) {
            faltan += Math.max(0, parseInt(faltanFoto[cid], 10) || 0);
        });
        var subidas = subidasPendientes();
        return PURO.estaCompleto({
            faltanFotos: faltan,
            subidas: subidas,
            // OJO con la polaridad: `bloqueos.validez === true` significa BLOQUEADO
            // (la validez rechaza), y el predicado pide "la validez ACEPTA la compra".
            // Sin negar, la ficha completa nunca montaba (lo atrapo la puerta 036).
            validez: !bloqueos.validez
        });
    }

    /** Spec 005 (T008) + spec 022 (D2): el boton combina todo lo que bloquea. */
    function refrescarCarrito() {
        var b = botonWoo();
        if (!b) { return; }
        // Spec 036 (T022/D8): `subidas` = la cola (fotos + textos) NO esta vacia.
        // El boton se habilita recien cuando se vacia.
        bloqueos.subidas = subidasPendientes() > 0;
        var bloqueado = !!(bloqueos.vistas || bloqueos.validez || bloqueos.minimos || bloqueos.subidas);
        // Spec 046 (U1): el boton NO se deshabilita: queda clicable para poder
        // avisar al comprador. `aria-disabled` + las ayudas visuales lo muestran
        // apagado, y el guard del submit evita el add-to-cart.
        b.disabled = false;
        b.setAttribute('aria-disabled', bloqueado ? 'true' : 'false');
        b.classList.toggle('pmu-bloqueado', bloqueado);
        b.style.opacity = bloqueado ? '0.6' : '';
        b.style.cursor = bloqueado ? 'not-allowed' : '';
    }

    /**
     * Spec 022 (D2/D6): bloquea el carrito y avisa en la ficha mientras falten
     * fotos (`min` de las ranuras). Con todo completo no dice nada. La
     * declaracion (`minimos`) viaja al servidor, que la valida contando los
     * archivos REALES del item (el servidor no puede leer las ranuras: viven
     * en el `campo.js` y PHP no evalua JS).
     */
    function refrescarMinimos() {
        var faltan = 0;
        Object.keys(faltanFoto).forEach(function (cid) {
            faltan += Math.max(0, parseInt(faltanFoto[cid], 10) || 0);
        });
        bloqueos.minimos = faltan > 0;
        var panel = raiz();
        if (panel) {
            var aviso = panel.querySelector('.pmu-minimos-aviso');
            if (!aviso) {
                aviso = document.createElement('p');
                aviso.className = 'pmu-minimos-aviso pmu-aviso';
                aviso.setAttribute('role', 'alert');
                panel.appendChild(aviso);
            }
            var mostrar = avisosActivos && (faltan > 0 || bloqueos.subidas);
            if (mostrar && faltan > 0) {
                aviso.textContent = 'Faltan ' + faltan + ' foto(s) por cargar.';
                aviso.style.display = '';
            } else if (mostrar) {
                // Spec 039 (H5): si lo unico que falta es que termine la cola, se dice
                // CUANTO queda (no solo que "algo" pasa): el comprador no se queda
                // mirando un boton apagado sin explicacion.
                var det = { total: 0, campos: {} };
                try {
                    var apiDet = (global.PMU_API && global.PMU_API.subidas
                        && typeof global.PMU_API.subidas.detalle === 'function')
                        ? global.PMU_API.subidas.detalle() : null;
                    if (apiDet) { det = apiDet; }
                } catch (e) { /* sin detalle: se avisa con el total */ }
                var n = parseInt(det.total, 10) || 0;
                aviso.textContent = (n > 0)
                    ? 'Estamos recibiendo tus archivos (' + n + ' pendiente' + (n === 1 ? '' : 's') + ').'
                    : 'Estamos recibiendo tus archivos.';
                aviso.style.display = '';
            } else {
                aviso.textContent = '';
                aviso.style.display = 'none';
            }
        }
        refrescarCarrito();
        agendarMontaje();
        return faltan;
    }

    /**
     * Spec 005 (T006/T007/T008): evalua las valideces de la ficha con los
     * valores actuales, muestra el PRIMER mensaje_html de las fallidas al final
     * de los campos, actualiza el bloqueo del boton y (con manage_options)
     * deja el diagnostico en la consola del navegador.
     */
    function aplicarFiltro() {
        if (!ficha || !(ficha.pdfs || []).length) { return null; }
        var valores = (global.PMU_API && global.PMU_API.valores()) || {};
        var res = PURO.filtrarPdfs(ficha.pdfs, valores);
        filtroActual = res;
        var panel = raiz();
        if (panel) {
            var aviso = panel.querySelector('.pmu-validez-aviso');
            if (!aviso) {
                aviso = document.createElement('div');
                aviso.className = 'pmu-validez-aviso pmu-aviso';
                aviso.setAttribute('role', 'alert');
                panel.appendChild(aviso);
            }
            if (res.mensaje) {
                // HTML ya saneado por allowlist al guardar (wp_kses).
                aviso.innerHTML = res.mensaje;
                aviso.style.display = '';
            } else {
                aviso.innerHTML = '';
                aviso.style.display = 'none';
            }
        }
        if (ficha.admin && global.console && console.warn) {
            console.warn('[PersonalizadorPDF] 005 validez', {
                elegibles: res.elegibles.map(function (p) { return p.pdf; }),
                fallidas: res.fallidas.map(function (f) {
                    return {
                        pdf: f.asoc && f.asoc.pdf,
                        validez: f.asoc && f.asoc.validez,
                        error: (f.compilada && f.compilada.error) || ''
                    };
                }),
                mensaje: res.mensaje,
                bloqueo: res.bloqueo,
                valores: valores
            });
        }
        bloqueos.validez = !!res.bloqueo;
        refrescarCarrito();
        agendarMontaje();
        return res;
    }

    /** Elegibles declarados ahora mismo (spec 005): [] si no hay filtro. */
    function elegibles() {
        var res = filtroActual || aplicarFiltro();
        return res && res.elegibles ? res.elegibles : [];
    }

    /** Inyecta (o actualiza) un input oculto en el form del carrito. */
    function inyectar(form, nombre, valor) {
        var campo = form.querySelector('input[name="' + nombre + '"]');
        if (!campo) {
            campo = document.createElement('input');
            campo.type = 'hidden';
            campo.name = nombre;
            form.appendChild(campo);
        }
        campo.value = valor;
    }

    /**
     * T015: intercept del submit del carrito. Envia la meta canonica (pmu_sid/
     * pmu_item_key) y congela las vistas aprobadas (pmu_mockups = {id: webp}).
     * Submit NATIVO con inputs ocultos: nunca se lee form.action (norma §11).
     */
    function engancharCarrito() {
        var form = document.querySelector('form.cart');
        if (!form || form.getAttribute('data-pmu-carrito') === '1') { return; }
        form.setAttribute('data-pmu-carrito', '1');
        // Spec 046 (U1): el boton queda clicable (`aria-disabled`) para poder
        // avisar; este guard es el que impide el add-to-cart cuando hay bloqueos.
        form.addEventListener('click', function (e) {
            var btn = (e.target && e.target.closest) ? e.target.closest('.single_add_to_cart_button') : null;
            if (!btn || btn.getAttribute('aria-disabled') !== 'true') { return; }
            e.preventDefault();
            e.stopImmediatePropagation();
            if (global.PMU_API && typeof global.PMU_API.activarAvisos === 'function') {
                global.PMU_API.activarAvisos();
            }
        }, true);
        form.addEventListener('submit', function (e) {
            var b = botonWoo();
            if (b && b.getAttribute('aria-disabled') === 'true') {
                e.preventDefault();
                if (global.PMU_API && typeof global.PMU_API.activarAvisos === 'function') {
                    global.PMU_API.activarAvisos();
                }
                return;
            }
            if (!global.PMU_API) { return; }
            // US3 (T018/T019): sin sesion (omisible sin vistas) se envian los
            // valores del panel y el SERVIDOR crea el item omisible.
            inyectar(form, 'pmu_valores', JSON.stringify(global.PMU_API.valores()));
            // Spec 022 (D3): total exigido por campo (suma de los `min` de las
            // ranuras). El servidor lo valida contando los archivos reales.
            inyectar(form, 'pmu_minimos', JSON.stringify(minimos));
            if (!global.PMU_API.sesion) { return; }
            var webps = {};
            (galeriaActual && galeriaActual.vistas || []).forEach(function (v) {
                if (v.canvas && v.mockup && v.mockup.id) {
                    try {
                        var url = v.canvas.toDataURL('image/webp', 0.9);
                        if (String(url).indexOf('data:image/webp') === 0) {
                            webps[v.mockup.id] = url;
                        }
                    } catch (e) { /* sin webp: sin_vista, reintento al descargar */ }
                }
            });
            inyectar(form, 'pmu_sid', global.PMU_API.sesion.sid);
            inyectar(form, 'pmu_item_key', global.PMU_API.sesion.item_key);
            inyectar(form, 'pmu_mockups', JSON.stringify(webps));
            // Spec 035 (§3.5): las vistas que el comprador REALMENTE vio. El servidor
            // las guarda al congelar y las republica en la ficha, asi el item que
            // cambia de clave (`draft` -> `cart_item_key`) no vuelve a exigirlas.
            inyectar(form, 'pmu_vistas', JSON.stringify(vistosActuales()));
            // Spec 005 (T009): snapshot declarado = elegibles de este momento.
            inyectar(form, 'pmu_pdfs', JSON.stringify(elegibles().map(function (p) { return p.pdf; })));
        });
    }

    /**
     * Render parcial (T016): hash ya generado en el pool del item -> URL del
     * PNG existente (evita re-renderizar y re-subir lo que no cambio).
     */
    function poolPrevio(pdf, archivos, poolUrl) {
        var mapa = {};
        (archivos || []).forEach(function (f) {
            if (!f || String(f.pdf) !== String(pdf)) { return; }
            mapa[String(f.hash)] = poolUrl + String(f.file);
        });
        return mapa;
    }

    /**
     * Genera la vista de UN pdf: concilia, renderiza, sube y compone. Con
     * `previo` (render parcial, T016) cada instancia cuyo hash ya existe en el
     * pool se RESUELVE con la URL del PNG guardado (sin re-render ni subida).
     */
    /**
     * Spec 029 (D1): REGISTRA las fotos del comprador, sin copiarlas. Un POST
     * por grupo con los ids de subida POR INSTANCIA (`''` = instancia sin
     * valor); el servidor escribe la fila del manifest apuntando a
     * `subidas/{id}.{ext}` y valida cada id contra `manifest.subidas[]` (si no
     * existe, esa instancia no se dibuja: nunca una ruta inventada).
     *
     * Antes cada instancia descargaba su subida, la rasterizaba al hueco y la
     * subia al pool: con 100 instancias y la misma foto eran 100 copias
     * identicas (red, disco y una recompresion WebP→WebP de mas). La subida ya
     * ES la imagen compuesta (el selector la rasteriza al lienzo, spec 028 D11).
     *
     * Devuelve, por instancia, la URL con la que el mockup dibuja el hueco: se
     * resuelve UNA vez por id (la misma foto puede estar en varias instancias).
     */
    function registrarFotos(fotos, sid, itemKey, pdfDatos, grupos) {
        var porGrupo = {};
        // Todos los grupos de imagen se registran, incluso SIN fotos: un grupo
        // vaciado tiene que BORRAR sus filas (si no, el PDF seguiria usando la
        // foto que el comprador saco).
        (grupos || []).forEach(function (gid) { porGrupo[gid] = porGrupo[gid] || []; });
        (fotos || []).forEach(function (f) {
            (porGrupo[f.gid] = porGrupo[f.gid] || []).push(f);
        });
        if (!Object.keys(porGrupo).length) { return Promise.resolve([]); }
        var urls = {};   // id -> promesa de URL (una resolucion por foto)
        var urlDe = function (id) {
            if (!urls[id]) { urls[id] = urlDeSubida(sid, itemKey, id); }
            return urls[id];
        };
        return Promise.all(Object.keys(porGrupo).map(function (gid) {
            var lista = porGrupo[gid];
            var maxI = 0;
            lista.forEach(function (f) { if (f.i > maxI) { maxI = f.i; } });
            var ids = [];
            for (var i = 0; i <= maxI; i++) { ids.push(''); }
            lista.forEach(function (f) { ids[f.i] = String(f.id); });
            // La cola por grupo (RC4.6.11) sigue valiendo: el registro de un
            // grupo no se cruza con otro trabajo del mismo grupo.
            return PURO.enCola(colasPool, String(pdfDatos.pdf) + '|' + String(gid), function () {
                return registrarGrupo(sid, itemKey, pdfDatos.pdf, gid, ids);
            }).then(function () {
                return Promise.all(lista.map(function (f) {
                    return urlDe(String(f.id)).then(function (url) {
                        return url ? { gid: gid, i: f.i, url: url } : null;
                    });
                }));
            });
        })).then(function (porGrupoResultados) {
            var plano = [];
            (porGrupoResultados || []).forEach(function (g) {
                plano = plano.concat(g || []);
            });
            return plano;
        });
    }

    /** POST de registro de un grupo (ids por instancia): sin bytes. */
    function registrarGrupo(sid, itemKey, pdf, gid, ids) {
        var fd = new FormData();
        fd.append('action', 'personalizador_pdf_pool');
        fd.append('_wpnonce', cfg.nonceVistaPrevia || '');
        fd.append('sid', sid);
        fd.append('item_key', itemKey);
        fd.append('pdf', pdf);
        fd.append('grupo', gid);
        // Spec 035 (T014/D2): cada instancia viaja con su RECETA cuando se conoce
        // (el recorte que el comprador acaba de ver): el servidor guarda esa
        // composicion exacta. Sin receta conocida viaja solo el id y el servidor
        // la resuelve de la fila del original (formato de la 029).
        var entradas = (ids || []).map(function (id) {
            var s = String(id || '');
            var r = (s !== '') ? recetaLocal(s) : null;
            return r ? { id: s, receta: r } : s;
        });
        fd.append('fotos', JSON.stringify(entradas));
        return postAjax(fd).then(function (json) {
            if (!json || !json.success) {
                throw new Error((json && json.data) || 'motor:pool:falla');
            }
            return json.data;
        });
    }

    /**
     * Spec 029 (D2): colapsa los pendientes de TEXTO de un grupo cuando TODAS
     * sus instancias tienen el mismo hash (mismo texto, preset y overrides):
     * queda una entrada con `repite` = cuantas instancias cubre, asi se
     * renderiza y se sube UNA vez (el Motor la replica a todo el grupo).
     *
     * La lista que consume el Motor es POSICIONAL, asi que la dedup es por grupo
     * y solo si es TOTAL: con textos distintos hace falta una fila por instancia.
     */
    function dedupPendientes(pendientes) {
        var porGrupo = {};
        (pendientes || []).forEach(function (p) {
            (porGrupo[p.gid] = porGrupo[p.gid] || []).push(p);
        });
        var out = [];
        Object.keys(porGrupo).forEach(function (gid) {
            var lista = porGrupo[gid];
            var iguales = lista.every(function (p) { return p.hash === lista[0].hash; });
            if (!iguales) {
                out = out.concat(lista);
                return;
            }
            lista[0].repite = lista.length;
            out.push(lista[0]);
        });
        return out;
    }

    /**
     * Spec 035 (T014/D2): objectURL del recorte compuesto en ESTA pestana. La
     * foto que el comprador acaba de ajustar se dibuja sin pedir nada al
     * servidor (0 red) y sin subir una copia. `null` tras recargar, o para una
     * foto que viene de otro item.
     */
    function recorteLocal(id) {
        var k = String(id || '');
        // Spec 043 (fix): el modulo manda; `PMU_FICHA` es el respaldo.
        if (recortesMem[k]) { return recortesMem[k]; }
        var mapa = (global.PMU_FICHA && global.PMU_FICHA.recortes) || null;
        return (mapa && mapa[k]) ? String(mapa[k]) : null;
    }

    // Spec 043 (fix 2026-11-22): recorte local por id, en el MODULO (no depende de
    // que `window.PMU_FICHA` exista o no sea reemplazado).
    var recortesMem = {};

    /** Receta publicada de una foto subida (la que viajo con su subida). */
    function recetaLocal(id) {
        var mapa = (global.PMU_FICHA && global.PMU_FICHA.recetas) || null;
        return (mapa && mapa[String(id)]) ? mapa[String(id)] : null;
    }

    /**
     * Spec 043 (fix 2026-11-22): recorte LOCAL por grupo/instancia (`gid-i` -> URL).
     * Es el blob que compuso el selector al guardar: si esta, el mockup lo dibuja
     * DIRECTO (0 POST, 0 encode) en vez del PNG del pool.
     */
    function recortesLocales(fotos) {
        var mapa = {};
        (fotos || []).forEach(function (f) {
            if (!f || !f.id) { return; }
            var url = recorteLocal(f.id);
            if (url) { mapa[f.gid + '-' + f.i] = url; }
        });
        return mapa;
    }

    /**
     * Publica el recorte local de una foto recien subida; lo llama el cargador
     * (una vez por foto). El mapa vive en `PMU_FICHA` y muere con la pestana.
     */
    function anotarRecorte(id, url, receta) {
        var clave = String(id || '');
        if (clave === '') { return; }
        // Spec 043 (fix 2026-11-22): el recorte se guarda en el MODULO
        // (`recortesMem`) y, si hay ficha, tambien en `window.PMU_FICHA`.
        if (url) { recortesMem[clave] = String(url); }
        var ficha = global.PMU_FICHA
            || (typeof window !== 'undefined' ? window.PMU_FICHA : null);
        if (url && ficha) {
            global.PMU_FICHA = ficha;
            ficha.recortes = ficha.recortes || {};
            var recorteAnterior = String(ficha.recortes[clave] || '');
            ficha.recortes[clave] = String(url);
            // Spec 043 (fix 2026-11-22): si el recorte cambio (el comprador
            // reencuadro una foto existente), el memo `id -> url` tiene que caer:
            // si no, la miniatura y la vista previa siguen dibujando la foto SIN
            // recortar hasta que se recarga la pagina.
            if (recorteAnterior !== String(url)
                && global.PMU_API && typeof global.PMU_API.invalidarUrl === 'function') {
                global.PMU_API.invalidarUrl(clave);
            }
        }
        if (receta) {
            global.PMU_FICHA.recetas = global.PMU_FICHA.recetas || {};
            global.PMU_FICHA.recetas[clave] = receta;
        }
    }

    /** URL de la foto subida `id` (null si no existe en el manifest). */
    function urlDeSubida(sid, itemKey, id) {
        if (!id) { return Promise.resolve(null); }
        // Spec 035 (T014/D2): el recorte de ESTA pestana manda sobre la foto del
        // servidor (que desde la 035 guarda el ORIGINAL, sin recortar): la tira de
        // la ranura y la vista previa muestran lo que el comprador compuso, sin un
        // solo POST. Sin recorte local (recarga, re-edicion) se resuelve por el
        // servidor. Unico punto de verdad: lo usan `registrarFotos` y la ficha.
        var localRec = recorteLocal(id);
        if (localRec) { return Promise.resolve(localRec); }
        if (!sid || !itemKey) { return Promise.resolve(null); }
        // Spec 030 (D23/T046): si la ficha ya publico la URL de esa foto (mapa `id -> url` de
        // lo cargado), se reusa: navegar el visor o repintar la tira cuesta **0 POST**.
        var mapa = (window.PMU_FICHA && PMU_FICHA.urls) || null;
        if (mapa && mapa[String(id)]) { return Promise.resolve(String(mapa[String(id)])); }
        var fd = new FormData();
        fd.append('action', 'personalizador_pdf_subida_url');
        fd.append('_wpnonce', cfg.nonceVistaPrevia || '');
        fd.append('sid', sid);
        fd.append('item_key', itemKey);
        fd.append('id', id);
        return fetch(cfg.ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (json) {
                if (!json || !json.success || !json.data || !json.data.url) { return null; }
                // Se ANOTA: la proxima resolucion de esa foto sale del mapa (una vez por foto).
                if (window.PMU_FICHA && window.PMU_FICHA.urls) {
                    window.PMU_FICHA.urls[String(id)] = String(json.data.url);
                }
                return json.data.url;
            })
            .catch(function () { return null; });
    }

    /**
     * Spec 026 (D2): el tipo REAL de un blob, por su firma. `toBlob('image/webp')`
     * cae a PNG **en silencio** si el navegador no sabe codificar WebP: nunca
     * se inventa el formato.
     */
    /**
     * Spec 036 (T021/D9, P7): las creaciones de TextMuy viajan en **WebP** y al
     * cap maximo de las fotos (`PMUFotos.medidasAcotadas`, factor UNIFORME: nunca
     * deforma). Sin canvas o sin WebP se devuelve el blob ORIGINAL: el Motor
     * encaja igual (contain) y la vista previa sigue siendo el PDF.
     */
    function acotarYWebp(blob, w, h) {
        if (!blob || typeof document === 'undefined' || typeof Image === 'undefined') {
            return Promise.resolve(blob);
        }
        var medir = (global.PMUFotos && typeof global.PMUFotos.medidasAcotadas === 'function')
            ? global.PMUFotos.medidasAcotadas : null;
        return new Promise(function (resolver) {
            var url = null;
            try {
                url = URL.createObjectURL(blob);
            } catch (e) {
                resolver(blob);
                return;
            }
            var cerrar = function (valor) {
                try { URL.revokeObjectURL(url); } catch (e) { /* nada */ }
                resolver(valor);
            };
            var img = new Image();
            img.onerror = function () { cerrar(blob); };
            img.onload = function () {
                try {
                    var iw = img.naturalWidth || w || 1;
                    var ih = img.naturalHeight || h || 1;
                    var m = medir ? medir(iw, ih) : { w: iw, h: ih };
                    var c = document.createElement('canvas');
                    c.width = m.w;
                    c.height = m.h;
                    c.getContext('2d').drawImage(img, 0, 0, m.w, m.h);
                    if (typeof c.toBlob !== 'function') { cerrar(blob); return; }
                    c.toBlob(function (out) {
                        // Sin soporte de WebP, `toBlob` cae a PNG EN SILENCIO: se
                        // devuelve el original (no se recomprime de gusto).
                        cerrar((out && out.type === 'image/webp') ? out : blob);
                    }, 'image/webp', 0.85);
                } catch (e) {
                    cerrar(blob);
                }
            };
            img.src = url;
        });
    }

    function tipoDeBlob(blob) {
        if (!blob) { return ''; }
        return (blob.size >= 12 && blob.type === 'image/webp') ? 'webp' : 'png';
    }

    function generarPdf(pdfDatos, sid, itemKey, vista, previo) {
        previo = previo || { mapa: {} };
        var valores = (global.PMU_API && global.PMU_API.valores()) || {};
        var pendientes = [];
        var avisos = [];
        var fotos = [];       // grupos `imagen`: una entrada por instancia (spec 012, T027)
        var gruposImagen = []; // spec 029: TODOS los grupos de imagen (aunque queden sin fotos)
        (pdfDatos.grupos || []).forEach(function (g) {
            if (g.tipo === 'imagen') {
                gruposImagen.push(g.id);
                // Foto del comprador: se resuelve el id contra manifest.subidas[]
                // y se rasteriza al tamano del hueco. Si un id no existe, NO se
                // inventa nada: esa instancia se omite (D17).
                var cImg = PURO.conciliarGrupo(g, valores);
                if (cImg.nota) { avisos.push(cImg.nota); }
                cImg.textos.forEach(function (idSubida, i) {
                    if (idSubida === '' || idSubida === null) { return; }
                    fotos.push({ gid: g.id, i: i, id: idSubida, g: g, primero: i === 0 });
                });
                return;
            }
            if (g.tipo !== 'texto' || !g.preset) { return; }
            // Spec 015 (T013/T015): settings es SOLO lista de referencias a
            // campos `opciones`; se resuelven en orden y se fusionan. Los
            // avisos (JSON invalido, texto literal) van al panel sin frenar.
            var ov = PURO.resolverOverrides(g.settings, valores);
            if (ov.avisos.length) { avisos.push(ov.avisos.join(' ')); }
            var c = PURO.conciliarGrupo(g, valores);
            // D17/D18/D19: `nota` es un INFORME, no un bloqueo. Los espacios sin
            // valor se omiten del pool y el hueco queda transparente.
            if (c.nota) { avisos.push(c.nota); }
            c.textos.forEach(function (texto, i) {
                if (texto === '' || texto === null) { return; }  // instancia sin valor
                // FR-005 (T016): los overrides resueltos entran en la clave.
                var hash = PURO.hashRender(texto, g.preset, g.settings, g.w, g.h, ov.clave);
                pendientes.push({
                    gid: g.id, i: i, texto: texto, g: g, primero: i === 0,
                    urlGuardada: previo.mapa[hash] || null,
                    overrides: ov.overrides, ovClave: ov.clave
                });
            });
        });
        // Spec 029 (D2): el texto se renderiza y se sube UNA vez por grupo cuando
        // todas sus instancias llevan el mismo (antes: una vez por instancia).
        pendientes = dedupPendientes(pendientes);
        // Las fotos se REGISTRAN por su cuenta (sin copiarse) y se esperan junto
        // al texto.
        // Spec 043 (fix 2026-11-22): si TODOS los grupos de imagen tienen recorte
        // local, no se rasteriza ni se sube nada al pool: el mockup dibuja el
        // blob local (0 POST, 0 encode). Si falta alguno, se cae al camino de
        // siempre (pool) para no romper la vista.
        var localesFotos = recortesLocales(fotos);
        var fotosCubiertas = gruposImagen.length > 0 && fotos.length > 0
            && fotos.every(function (f) { return !!localesFotos[f.gid + '-' + f.i]; });
        var trabajoFotos = fotosCubiertas
            ? Promise.resolve([])
            : registrarFotos(fotos, sid, itemKey, pdfDatos, gruposImagen);
        if (avisos.length) { mostrarAviso(pdfDatos, avisos.join(' ')); }
        if (!pendientes.length && !fotos.length && !gruposImagen.length) {
            var esperaBloq = vista.marco.querySelector('.pmu-gal-espera');
            if (esperaBloq) {
                esperaBloq.textContent = avisos.length ? 'Sin vista previa disponible' : 'Generando vista previa';
            }
            return Promise.resolve();
        }
        // Solo renderiza lo que NO esta en el pool (render parcial, T016).
        var nuevos = pendientes.filter(function (p) { return !p.urlGuardada; });
        // Sin texto nuevo que renderizar NO se carga el motor TextMuy: un PDF
        // de solo-imagen no debe depender de que el iframe de render cargue
        // (si falla, la vista se marcaba rota y aparecia "no hay vista previa").
        var promesaRender = nuevos.length
            ? renderCore().then(function (core) {
                var items = nuevos.map(function (p) {
                    var it = { id: p.gid + '-' + (p.i + 1), text: p.texto, preset: p.g.preset, width: p.g.w, height: p.g.h };
                    // FR-003 (spec 015, T014): el objeto fusionado viaja como
                    // `overrides`; TextMuy lo mergeDeep sobre el preset del hueco
                    // (api.js:271). Sin `settings` string (H4).
                    if (p.overrides) { it.overrides = p.overrides; }
                    return it;
                });
                return core.TextMuyAPI.renderBatch(items);
            })
            : Promise.resolve([]);
        return promesaRender.then(function (out) {
            var porId = {};
            (out || []).forEach(function (r) { porId[r.id] = r.blob; });
            // RC4.6.11: las subidas del pool van EN COLA por grupo. El limpiar
            // (regeneracion idempotente) va PRIMERO en la cola del grupo y se
            // espera; despues las instancias suben en paralelo. Antes el
            // limpiar viajaba en una subida mas de la rafaga y podia borrar
            // subidas del mismo grupo que llegaron antes (pool sin filas ->
            // capa gris en el mockup).
            var porGrupo = {};
            nuevos.forEach(function (p) {
                var blob = porId[p.gid + '-' + (p.i + 1)];
                if (!blob) { return; }
                (porGrupo[p.gid] = porGrupo[p.gid] || []).push({ p: p, blob: blob });
            });
            // El limpiar solo se manda cuando la corrida regenera el grupo
            // COMPLETO (sin render parcial): asi una re-edicion con hashes
            // reusados no borra las filas que conserva del pool.
            var regeneraCompleto = nuevos.length === pendientes.length;
            var subirPool2 = function (item, limpiar, blob) {
                return subirPool(sid, itemKey, pdfDatos.pdf, item.p.gid, blob, {
                    valor: item.p.texto, preset: item.p.g.preset, settings: item.p.g.settings, w: item.p.g.w, h: item.p.g.h,
                    // Spec 029 (D3): POSICION de la instancia. La entrada que
                    // colapsa el grupo (D2) va con 0: el Motor la replica.
                    indice: (item.p.repite > 1) ? 0 : item.p.i,
                    // FR-005 (T016): el MISMO string que entro al hash del
                    // cliente; el servidor lo concatena igual en hash_pool().
                    ovClave: item.p.ovClave
                }, limpiar, tipoDeBlob(blob));
            };
            /**
             * Spec 036 (T019-T021, D9): la subida de UNA creacion de texto.
             *
             * - SLOT `pdf|gid|indice`: serializa y aplica "la ultima version manda"
             *   (una re-edicion del mismo hueco descarta la corrida anterior sin
             *   gastar red);
             * - CONTENIDO (hash del render): el mismo texto nunca se sube dos veces;
             * - WebP + cap maximo (P7) antes de viajar.
             */
            var subirUna = function (item, limpiar) {
                var claveSlot = String(pdfDatos.pdf) + '|' + String(item.p.gid) + '|' + String(item.p.i);
                var marca = PURO.marcaSlot(generacionSlot, claveSlot);
                var firma = String(item.p.hash || '');
                if (firma !== '' && subidasPorHash[firma]) { return subidasPorHash[firma]; }
                poolEnVuelo++;
                refrescarCarrito();
                var promesa = PURO.enCola(colasSlot, claveSlot, function () {
                    if (!PURO.slotVigente(generacionSlot, claveSlot, marca)) {
                        return Promise.resolve({ descartada: true });
                    }
                    return acotarYWebp(item.blob, item.p.g.w, item.p.g.h).then(function (blob) {
                        return subirPool2(item, limpiar, blob);
                    });
                });
                var fin = function () {
                    poolEnVuelo = Math.max(0, poolEnVuelo - 1);
                    refrescarCarrito();
                    // Spec 036 (T025): con la cola vacia la ficha puede quedar
                    // "completa": se intenta el auto-montaje.
                    agendarMontaje();
                };
                promesa.then(fin, fin);
                if (firma !== '') {
                    subidasPorHash[firma] = promesa;
                    // Si falla, se libera la firma: un reintento tiene que poder subir.
                    promesa.catch(function () {
                        if (subidasPorHash[firma] === promesa) { delete subidasPorHash[firma]; }
                    });
                }
                return promesa;
            };
            var subidas = Object.keys(porGrupo).map(function (gid) {
                var lista = porGrupo[gid];
                return PURO.enCola(colasPool, String(pdfDatos.pdf) + '|' + String(gid), function () {
                    var primera = lista[0];
                    return subirUna(primera, regeneraCompleto).then(function () {
                        return Promise.all(lista.slice(1).map(function (item) {
                            return subirUna(item, false);
                        }));
                    });
                });
            });
            // Las fotos se esperan junto al texto: la composicion del mockup solo
            // arranca cuando TODAS las imagenes estan en el pool (spec 012, T027).
            // `trabajoFotos` resuelve a [{gid, i, blob}] (o null por instancia):
            // se espera aparte para poder incorporarlas a pngsPorGrupo.
            return Promise.all(subidas).then(function () {
                return trabajoFotos;
            }).then(function (fotosListas) {
                var pngsPorGrupo = {};
                pendientes.forEach(function (p) {
                    var recurso = p.urlGuardada || porId[p.gid + '-' + (p.i + 1)];
                    if (!recurso) { return; }
                    var lista = pngsPorGrupo[p.gid] || [];
                    // Spec 029 (D2): la entrada colapsada cubre TODAS las
                    // instancias del grupo: el mismo recurso se repite (la
                    // composicion resuelve la capa por indice de instancia).
                    for (var k = 0; k < (p.repite || 1); k++) { lista.push(recurso); }
                    pngsPorGrupo[p.gid] = lista;
                });
                // Spec 029 (D1): las fotos del comprador se dibujan con la URL de
                // la SUBIDA (no hay copia en el pool): una entrada por instancia.
                (fotosListas || []).forEach(function (t) {
                    if (!t || !t.url) { return; }
                    var listaF = pngsPorGrupo[t.gid] || [];
                    listaF[t.i] = t.url;
                    pngsPorGrupo[t.gid] = listaF;
                });
                // Spec 043 (fix): el recorte local MANDA sobre el pool (misma
                // resolucion que el PNG del grupo, sin red).
                Object.keys(localesFotos).forEach(function (k) {
                    var partesK = String(k).split('-');
                    var gidK = partesK[0];
                    var iK = parseInt(partesK[1], 10) || 0;
                    var listaL = pngsPorGrupo[gidK] || [];
                    listaL[iK] = localesFotos[k];
                    pngsPorGrupo[gidK] = listaL;
                });
                return componerMockup(pdfDatos, vista.mockup, pngsPorGrupo).then(function (canvas) {
                    var espera = vista.marco.querySelector('.pmu-gal-espera');
                    if (espera) { espera.remove(); }
                    vista.canvas = canvas;
                    vista.marco.appendChild(canvas);
                });
            });
        }).catch(function (e) {
            // T021 (tolerancia): la vista rota se oculta (fotografia final, sin
            // marcos de editor) y el estado del manifest queda `sin_vista`
            // (el carrito se habilita igual: la venta nunca se bloquea).
            if (window.console && console.warn) { console.warn('[PersonalizadorPDF]', e); }
            vista.fallida = true;
            vista.marco.style.display = 'none';
            vista.marco.setAttribute('data-pmu-error', '1');
        });
    }
    /** Flujo completo de "Vista previa" (T014 + spec 005): draft -> pool -> galeria. */
    function generarVista() {
        if (!ficha || !global.PMU_API) { return Promise.resolve(); }
        aplicarFiltro();
        var fd = new FormData();
        fd.append('action', 'personalizador_pdf_vista_previa');
        fd.append('_wpnonce', cfg.nonceVistaPrevia || '');
        fd.append('pdf', ficha.pdf);
        fd.append('producto', String(ficha.producto || 0));
        // Spec 005 (T009): el navegador declara los elegibles; el servidor los
        // sanea (asociado + activo) antes de congelarlos en el item.
        fd.append('pmu_pdfs', JSON.stringify(elegibles().map(function (p) { return p.pdf; })));
        fd.append('valores', JSON.stringify(global.PMU_API.valores()));
        if (global.PMU_API.sesion && global.PMU_API.sesion.item_key) {
            // Re-edicion (T016): se reusa el item vigente (mismo item_key/pool).
            fd.append('item_key', global.PMU_API.sesion.item_key);
        }
        return postAjax(fd).then(function (json) {
            if (!json || !json.success) {
                throw new Error((json && json.data) || 'motor:previa:falla');
            }
            var datos = json.data;
            global.PMU_API.sesion = { sid: datos.sid, item_key: datos.item_key };
            var pdfs = (datos.pdfs || []).filter(function (p) { return p && p.pdf; });
            if (!pdfs.length) {
                pdfs = [{ pdf: ficha.pdf, grupos: [], fotos: {}, mockups: [] }];
            }
            // Spec 005 (T007): la galeria solo muestra mockups de los PDFs
            // elegibles (el servidor ya devolvio unicamente esos).
            var vistas = [];
            pdfs.forEach(function (pdfDatos) {
                var previo = { mapa: poolPrevio(pdfDatos.pdf, datos.archivos, datos.pool_url) };
                (pdfDatos.mockups || []).forEach(function (m) {
                    vistas.push({ mockup: m, pdfDatos: pdfDatos, previo: previo });
                });
            });
            var galeria = prepararGaleria(vistas, datos.item_key);
            if (!galeria || !galeria.vistas.length) {
                bloquearCarrito(false); // sin mockups: sin vista previa, venta libre (T021)
                return null;
            }
            return Promise.all(galeria.vistas.map(function (v) {
                return generarPdf(v.pdfDatos, datos.sid, datos.item_key, v, v.previo);
            })).then(function () {
                // T021: si TODAS las vistas fallaron no hay galeria: mensaje
                // "no hay vista previa" + carrito habilitado (venta asegurada).
                var quedan = galeria.podar ? galeria.podar() : galeria.vistas.length;
                if (quedan === 0) {
                    mostrarAviso(null, 'No hay vista previa disponible: podes comprar igual y la revisamos antes de la entrega.');
                }
                // Spec 035 (D11): el carrito NO se habilita por haber generado las vistas,
                // sino cuando no queda ninguna OBLIGATORIA sin ver. Con PDFs
                // omisibles el resultado es el de siempre (venta libre).
                refrescarVistas(galeria);
            });
        });
    }

    /**
     * Spec 036 (T025/T026/D3/D4): la galeria es AUTO-MONTADA.
     *
     * No hay boton "Vista previa": se monta sola cuando el predicado unico
     * "completo" (T006) pasa, y al editar un campo se REPINTA en el lugar
     * (`prepararGaleria` recrea el contenido del MISMO contenedor). La firma de
     * los valores evita repintados sin cambios (y el bucle pintar -> evento ->
     * pintar). Un fallo NUNCA bloquea la venta (D5).
     */
    var montaje = { enCurso: false, hecho: false, firma: null };
    var temporizadorMontaje = null;

    /** Firma del estado de los campos: solo se repinta si algo cambio de verdad. */
    function firmaFicha() {
        var valores = (global.PMU_API && global.PMU_API.valores) ? global.PMU_API.valores() : {};
        try {
            return JSON.stringify(valores || {});
        } catch (e) {
            return '';
        }
    }

    function autoMontar() {
        if (!ficha || !global.PMU_API) { return; }
        if (montaje.enCurso) { return; }
        if (!estaCompleto()) { return; }
        var firma = firmaFicha();
        if (montaje.hecho && montaje.firma === firma) { return; }
        montaje.enCurso = true;
        montaje.firma = firma;
        // `Promise.resolve().then(...)`: un throw SINCRONO de `generarVista()` no
        // deja `enCurso` colgado (y se reporta como fallo de montaje).
        Promise.resolve().then(function () { return generarVista(); }).then(function () {
            montaje.enCurso = false;
            montaje.hecho = true;
        }, function (e) {
            montaje.enCurso = false;
            // Un fallo se puede reintentar al siguiente cambio de los campos.
            montaje.firma = null;
            if (window.console && console.warn) { console.warn('[PersonalizadorPDF]', e); }
            mostrarAviso(null, (e && e.message) || 'No se pudo generar la vista previa.');
            // D5: la venta NUNCA queda bloqueada por un fallo de montaje.
            bloquearCarrito(false);
        });
    }

    /** Agrupa los cambios seguidos (tecleo, varias fotos) en UN solo montaje. */
    function agendarMontaje() {
        if (temporizadorMontaje) { clearTimeout(temporizadorMontaje); }
        temporizadorMontaje = setTimeout(function () {
            temporizadorMontaje = null;
            autoMontar();
        }, 400);
    }

    /** Punto de entrada (T012/T014/T016 + spec 005): campos + filtro + auto-montaje. */
    function iniciar() {
        var panel = raiz();
        if (!panel) { return null; }
        ficha = global.PMU_FICHA || {};
        if (!ficha.pdf || !(ficha.campos || []).length) {
            // Spec 018/019 (F3): el PDF esta activo pero no queda ningun campo
            // valido (ids borrados). Antes la ficha quedaba MUDA y parecia un bug
            // del cargador: se avisa con la causa y donde arreglarlo.
            if (ficha.pdf && typeof console !== 'undefined' && console.warn) {
                console.warn('[PMU] el PDF "' + ficha.pdf + '" esta activo pero no tiene campos validos'
                    + ' (revisa "Campos" en la consola: ids inexistentes).');
            }
            return null;
        }
        // Spec 005: asociaciones de la ficha (validez/bloquear/mensaje por PDF).
        if (!(ficha.pdfs || []).length) {
            ficha.pdfs = [{ pdf: ficha.pdf, validez: '', mensaje_html: '', bloquear: false }];
        }
        // Edicion (T016): valores guardados -> precarga de campos (ctx + inputs).
        // Spec 018 (T001): API PUBLICA antes de montar los campos.
        var api = {
            pdf: ficha.pdf,
            sesion: (ficha.sesion && ficha.sesion.item_key) ?
                { sid: ficha.sesion.sid, item_key: ficha.sesion.item_key } : null,
            valores: null,
            // El estado REAL se asigna al terminar `montarCampos`; mientras tanto es
            // un objeto vacio para que los callbacks (y el campo.js) no rompan.
            estado: {}
        };
        api.valores = function () { return api.estado; };
        // Spec 042: diagnostico del boton (vistas/minimos/validez/subidas).
        api.bloqueos = function () { return bloqueos; };
        // Spec 018 (T002/T003): metodos publicos.
        api.subirFoto = function (blob, campo, ctx) {
            return subirFoto(blob, campo ? (campo.id || campo) : campo, null, ctx);
        };
        // Spec 035 (T013/D2): el add-to-cart espera lo que este en vuelo antes de
        // mandar la personalizacion. `PMU_FICHA.subidas` es la puerta publica que
        // consume US3 para el aviso "Estamos recibiendo tus archivos".
        api.subidas = {
            vaciar: function () { return colaDeSubidas().vaciar(); },
            pendientes: function () { return colaDeSubidas().pendientes(); },
            // Spec 039 (H5): QUE queda en vuelo (no solo cuantas). Se cuenta por campo
            // desde los `campos` que ya tiene la cola, para que el aviso pueda decir
            // "estamos recibiendo N imagen(es)" y el comprador sepa que no esta colgado.
            detalle: function () {
                var c = colaDeSubidas();
                var total = (typeof c.pendientes === 'function')
                    ? (parseInt(c.pendientes(), 10) || 0) : 0;
                var porCampo = {};
                try {
                    var lista = (typeof c.lista === 'function') ? (c.lista() || []) : [];
                    lista.forEach(function (t) {
                        var cid = String((t && t.campo) || '');
                        var k = cid === '' ? '?' : cid;
                        porCampo[k] = (porCampo[k] || 0) + 1;
                    });
                } catch (e) { /* sin detalle: se reporta solo el total */ }
                return { total: total, campos: porCampo };
            }
        };
        // Spec 036 (T025): estado del auto-montaje (diagnostico y puertas).
        api.montaje = function () {
            return {
                completo: estaCompleto(),
                faltan: Object.keys(faltanFoto).map(function (cid) { return faltanFoto[cid]; })
                    .reduce(function (a, b) { return a + (parseInt(b, 10) || 0); }, 0),
                subidas: subidasPendientes(),
                validez: !bloqueos.validez,
                enCurso: montaje.enCurso,
                hecho: montaje.hecho
            };
        };
        // Spec 036 (T026/D4): repinta la galeria si algo cambio (lo llama cualquier
        // editor de campo; no hace nada si la firma de los valores es la misma).
        api.repintar = function () { agendarMontaje(); };
        // Spec 046 (U1): abre los avisos de faltantes (intento de compra).
        api.activarAvisos = function () {
            avisosActivos = true;
            refrescarMinimos();
            cargadores.forEach(function (c) {
                if (c && typeof c.mostrarAvisos === 'function') { c.mostrarAvisos(); }
            });
            // Spec 046 (FR-009): llevar al comprador al conflicto (sin abrir nada).
            var panel = raiz();
            if (!panel) { return; }
            var ir = function (el) {
                if (el && el.offsetParent !== null) {
                    try { el.scrollIntoView({ behavior: 'smooth', block: 'center' }); } catch (e) { }
                    return true;
                }
                return false;
            };
            // 1) Faltantes: la RANURA que falta (no el aviso global).
            var ranuras = panel.querySelectorAll('.cpmu-ranura');
            for (var i = 0; i < ranuras.length; i++) {
                var falta = ranuras[i].querySelector('.cpmu-falta');
                if (falta && !falta.hidden && ir(ranuras[i])) { return; }
            }
            // 2) Cola de subida -> aviso; 3) vistas -> galeria; 4) validez -> mensaje.
            if (ir(panel.querySelector('.pmu-minimos-aviso'))) { return; }
            if (ir(panel.querySelector('.pmu-gal-revisar'))) { return; }
            ir(panel.querySelector('.pmu-validez-aviso'));
        };
        global.PMU_FICHA = global.PMU_FICHA || {};
        global.PMU_FICHA.subidas = api.subidas;
        // Spec 030 (D23): mapa id -> url por pagina. La miniatura, el visor y el
        // recorte usan la MISMA URL, asi que el navegador la sirve de su cache y
        // navegar no hace NINGUNA peticion (antes cada paso pedia la URL por POST
        // y tardaba segundos). Se siembra con los `urls` que publica la ficha.
        var urlsResueltas = {};
        var anotarUrl = function (dato) {
            if (!dato || !dato.id || !dato.url) { return; }
            urlsResueltas[String(dato.id)] = String(dato.url);
        };
        Object.keys(ficha.urls || {}).forEach(function (k) {
            urlsResueltas[String(k)] = String(ficha.urls[k]);
        });
        api.anotarUrl = anotarUrl;
        // Spec 043 (fix 2026-11-22): el memo `id -> url` se puede invalidar cuando
        // llega un recorte nuevo (la foto cambio de encuadre en esta pestana).
        api.invalidarUrl = function (id) {
            if (id) { delete urlsResueltas[String(id)]; }
        };
        // Spec 043 (fix): el recorte local del modulo, visible para el mockup y
        // para diagnostico (`PMU_API.recorteLocal(id)`).
        api.recorteLocal = recorteLocal;
        // Spec 043 (fix): el selector publica el recorte local por esta via.
        api.anotarRecorte = anotarRecorte;
        api.urlDeRespaldo = function (id) {
            var m = (window.PMU_FICHA && window.PMU_FICHA.urls_respaldo) || {};
            var u = String(m[String(id || '')] || '');
            if (u) { return u; }
            var b = (window.PMU_FICHA && window.PMU_FICHA.biblioteca) || {};
            if (!b.endpoint || !id) { return ''; }
            return b.endpoint + '?action=personalizador_pdf_biblioteca&op=imagen&id='
                + encodeURIComponent(String(id)) + '&_wpnonce=' + encodeURIComponent(b.nonce || '');
        };
        api.urlDeSubida = function (id) {
            var clave = String(id || '');
            if (clave !== '' && urlsResueltas[clave]) {
                return Promise.resolve(urlsResueltas[clave]);
            }
            var ses = api.sesion || {};
            return urlDeSubida(ses.sid, ses.item_key, clave).then(function (url) {
                if (url) { urlsResueltas[clave] = String(url); }
                return url;
            });
        };
        // Spec 039 (D3): baja en el acto de una foto del item (fila del manifest +
        // archivo compartido si nadie mas lo usa). Espera a que la cola de subida
        // quede vacia (para no borrar algo que todavia se esta subiendo) e invalida
        // la copia local de la biblioteca.
        api.borrarFoto = function (id, confirmar) {
            var ses = api.sesion || {};
            var esperar = (typeof colaDeSubidas().vaciar === 'function')
                ? colaDeSubidas().vaciar() : Promise.resolve();
            return Promise.resolve(esperar).then(function () {
                var fd = new FormData();
                fd.append('action', 'personalizador_pdf_biblioteca');
                fd.append('op', 'borrar');
                fd.append('item_key', ses.item_key || '');
                fd.append('id', String(id || ''));
                fd.append('_wpnonce', cfg.nonceVistaPrevia || '');
                // Spec 040 (T020): segunda llamada (el comprador ya confirmo).
                if (confirmar) { fd.append('confirmar', '1'); }
                return postAjax(fd).then(function (json) {
                    if (!json || !json.success) {
                        throw new Error((json && json.data) || 'motor:borrar:falla');
                    }
                    // Spec 040 (T020): la imagen esta en carrito o en un pedido: el
                    // servidor NO borro nada y pide confirmacion explicita.
                    if (json.data && json.data.requiere_confirmacion) {
                        var errConf = new Error('La imagen esta en un carrito o en un pedido.');
                        errConf.referencias = json.data.referencias || {};
                        throw errConf;
                    }
                    // La tira cambio: se vuelve a pedir la lista (no se parchea).
                    if (window.PMUBiblioteca && typeof window.PMUBiblioteca.invalidar === 'function') {
                        window.PMUBiblioteca.invalidar();
                    }
                    return json.data || {};
                });
            });
        };
        // Spec 039 (D6): `api.usarBiblioteca` se retiro con la rama de reuso `Elegir`
        // (0 bytes). La tira de "Mis imagenes" carga directo (D4) y el servidor
        // deduplica por `sha` (D24 de la 035).
        // Spec 018 (T004): montar cargador desde el campo.
        api.montarCargador = function (el, opts) {
            opts = opts || {};
            var campo = opts.campo || {};
            if (!el) {
                // Spec 018 (fix): sin contenedor el cargador no tiene donde
                // dibujarse. Se avisa CON LA CAUSA (antes era mudo).
                if (typeof console !== 'undefined' && console.warn) {
                    console.warn('[PMU] el campo no tiene contenedor: agrega <div data-pmu-cargador></div> a su HTML.');
                }
                return null;
            }
            if (!window.CargadorPMU) {
                if (typeof console !== 'undefined' && console.warn) {
                    console.warn('[PMU] CargadorPMU no disponible: cargador-pmu.js no se cargo en esta pagina.');
                }
                return null;
            }
            var cid = parseInt(campo.id, 10) || 0;
            // Envoltura del grupo asociado a ESTE PDF (spec 016 F6): la guia del
            // recorte real. Se resuelve por id desde `PMU_FICHA.campos` porque el
            // `campo.js` solo conoce `ctx` (id + set).
            var defCampo = null;
            (ficha.campos || []).forEach(function (c) {
                if (c && parseInt(c.id, 10) === cid) { defCampo = c; }
            });
            var envoltura = opts.envoltura || (defCampo && defCampo.envoltura) || null;
            // Re-edicion: los ids guardados vienen de `PMU_FICHA.valores` (manifest),
            // que YA esta disponible durante el montaje. `api.estado` todavia se esta
            // llenando (la API se publica ANTES de montar: spec 018 T001).
            var idsIniciales = opts.idsIniciales;
            if (!idsIniciales) {
                var valsPrev = ficha.valores || {};
                var parPrev = valsPrev[cid] || valsPrev[String(cid)] || null;
                idsIniciales = idsDe((parPrev && parPrev.valor)
                    || (api.estado && api.estado[cid] && api.estado[cid].valor) || null);
            }
            // El cargador no pisa lo que publico el `campo.js` al montar: toma el
            // control del `valor` recien con la primera foto. Si el campo trae su
            // propio `onChange`, manda el campo.
            // Spec 019 (FR-002/003): el tamano final de cada ranura se resuelve ACA
            // (el `campo.js` solo declara `phsize`); con aviso si degrada o se acota.
            var ranuras = [];
            (opts.ranuras || []).forEach(function (r) {
                var nr = PURO.normalizarRanura(r, defCampo);
                if (nr.aviso && typeof console !== 'undefined' && console.warn) {
                    console.warn('[PMU] ranura ' + (nr.etiqueta || '') + ': ' + nr.aviso);
                }
                ranuras.push(nr);
            });
            if (!ranuras.length) {
                // Spec 018 (fix): un campo con 0 ranuras era MUDO (no se dibujaba
                // nada y no habia pista). El caso tipico: `RANURAS = []`.
                if (typeof console !== 'undefined' && console.warn) {
                    console.warn('[PMU] el campo declaro 0 ranuras: revisa RANURAS en su campo.js.');
                }
                return null;
            }
            var mio = false;
            var cargador = new window.CargadorPMU(el, {
                ranuras: ranuras,
                // Spec 044 (US2): la ficha ya normalizo con `defCampo`; el cargador
                // no vuelve a normalizar (antes se hacia dos veces).
                yaNormalizadas: true,
                envoltura: envoltura,
                // Spec 012 (fix): el valor guardado llega PLANO (`ids()` -> `idsPlanos`) y el
                // cargador restaura una entrada por RANURA. Aca `ranuras` ya esta armada;
                // sin esta conversion la foto guardada nunca se restauraba.
                idsIniciales: repartirPorRanura(idsIniciales, ranuras),
                // spec 049: recetas del item (id -> params v2) sembradas desde el manifest,
                // asi la miniatura abre con SU receta tras F5 (sin depender de la cache
                // de la biblioteca, que arranca fria y se invalidó al subir).
                recetasIniciales: (ficha.recetas && typeof ficha.recetas === 'object') ? ficha.recetas : null,
                // Spec 035 (T014/D2): el cargador publica el recorte local de cada
                // foto subida (objectURL) para que la vista previa dibuje sin red.
                onRecorte: function (id, url, receta) { anotarRecorte(id, url, receta); },
                urlDe: api.urlDeSubida,
                urlDeRespaldo: api.urlDeRespaldo,
                subir: function (blob, ctx) { return api.subirFoto(blob, cid, ctx); },
                // Spec 039 (D6): `usar` se retiro con la rama de reuso `Elegir`.
                onChange: function (est) {
                    if (cid < 1) { return; }
                    if (!api.estado[cid]) { api.estado[cid] = { valor: null, cliente: '' }; }
                    if (typeof opts.onChange === 'function') {
                        opts.onChange(est);
                    } else if (mio || (est.ids && est.ids.length > 0)) {
                        mio = true;
                        api.estado[cid].valor = est.ids;
                    }
                    // `array` si alguna ranura admite mas de una (FR-034).
                    api.estado[cid].listo = est.listo;
                    // Spec 022 (D2/D3/D6): el `min` de las ranuras bloquea la
                    // compra y se declara al servidor en el add-to-cart.
                    minimos[cid] = parseInt(est.minTotal, 10) || 0;
                    faltanFoto[cid] = parseInt(est.faltan, 10) || 0;
                    refrescarMinimos();
                }
            });
            // `montar()` se llama UNA sola vez: devuelve el cargador montado o null.
// Spec 043 (fix 2026-11-22): la instancia queda accesible para diagnostico
// (`el.__pmuCargador`), sin cambiar el contrato publico.
            el.__pmuCargador = cargador;
            var montado = cargador.montar();
            if (!montado && typeof console !== 'undefined' && console.warn) {
                console.warn('[PMU] CargadorPMU no dibujo la ranura (revisa w/h en RANURAS).');
            }
            if (montado) { cargadores.push(cargador); }   // spec 046 (U1): avisos al comprar
            return montado ? cargador : null;
        };
        // Spec 018 (T001/FIX): PUBLICAR la API COMPLETA **antes** de montar. El
        // `campo.js` de cada campo corre DENTRO de `montarCampos` y usa
        // `PMU_API.montarCargador`; si la API se publica despues, el cargador nunca
        // monta (el bug que dejaba `window.PMU_API === undefined` durante el montaje).
        global.PMU_API = api;
        api.estado = montarCampos(panel, ficha.campos, ficha.valores);
        // T006/T007: la validez se re-evalua al instante con cada cambio.
        panel.addEventListener('input', aplicarFiltro);
        panel.addEventListener('change', aplicarFiltro);
        aplicarFiltro();
        // US3 (T018): omisible NO oculta la vista previa (el comprador puede
        // pedirla igual): solo deja de bloquear el boton de comprar mientras
        // las vistas no estan listas. Si no pide vistas, el item omisible se
        // crea en el servidor al agregar (preview_estado=omisible).
        bloquearCarrito(!ficha.preview_omisible);
        engancharCarrito();
        // Spec 036 (T025/D3): NO hay boton "Vista previa". La galeria se monta SOLA en
        // cuanto la ficha queda "completa" (predicado unico, T006) y se repinta en
        // el lugar al editar (T026). Al abrir una personalizacion ya completa
        // (re-edicion desde el carrito) el primer montaje sale sin pulsar nada.
        agendarMontaje();
        return api;
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', iniciar);
    } else {
        iniciar();
    }

    global.PMU_Tienda = {
        iniciar: iniciar,
        montarCampos: montarCampos,
        puro: PURO,
        /**
         * Spec 035 (§3.5): estado de la galeria en SOLO LECTURA, para el recorrido
         * de navegador (que no puede ver las clausuras). Devuelve el ORDEN real de
         * las vistas, cuales son obligatorias, cuales quedaron vistas y cuantas
         * faltan. No expone nada escribible: la galeria sigue siendo la unica que
         * decide.
         */
        galeria: function () {
            if (!galeriaActual) { return null; }
            return {
                vistas: galeriaActual.vistas.map(function (v) {
                    return {
                        id: PURO.claveVisto(v),
                        pdf: (v.pdfDatos && v.pdfDatos.pdf) || '',
                        omisible: !!(v.pdfDatos && v.pdfDatos.preview_omisible),
                        fallida: !!v.fallida,
                        obligatoria: PURO.vistaObligatoria(v)
                    };
                }),
                idx: galeriaActual.idx,
                visto: Object.keys(galeriaActual.visto || {}),
                faltan: PURO.faltanVistas(galeriaActual.vistas, galeriaActual.visto),
                itemKey: galeriaActual.itemKey || ''
            };
        }
    };
})(typeof window !== 'undefined' ? window : globalThis);
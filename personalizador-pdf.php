<?php
/**
 * Plugin Name: Personalizador PDF
 * Description: Reemplaza placeholders (rectangulos 100% transparentes) en PDFs exportados desde CorelDRAW con imagenes reales por grupo de color. Motor 100% PHP, sin Python. Integra el sistema TextMuy (editor de estilos de texto) en la pestana "Estilos de Texto".
 * Version: 4.43.2
 * Author: Personalizador PDF
 * License: GPL-2.0+
 * Text Domain: personalizador-pdf
 *
 * @package PersonalizadorPDF
 */

if (!defined('ABSPATH')) {
    exit;
}

// Version: FUENTE UNICA = la cabecera `* Version:` de este fichero, que es la que
// WordPress lee para la pagina de plugins y para las actualizaciones. Antes
// estaba duplicada en un `define` y se desincronizo (cabecera 4.3.0 con define
// 4.2.2), lo que dejaba el cache-busting de CSS/JS congelado en la version vieja.
// Para cambiar la version: SOLO la cabecera de arriba.
if (!defined('PERSONALIZADOR_PDF_VERSION')) {
    $pmu_datos = get_file_data(__FILE__, ['Version' => 'Version']);
    define('PERSONALIZADOR_PDF_VERSION',
        (string)(!empty($pmu_datos['Version']) ? $pmu_datos['Version'] : '0.0.0'));
    unset($pmu_datos);
}
define('PERSONALIZADOR_PDF_PATH', plugin_dir_path(__FILE__));
define('PERSONALIZADOR_PDF_URL', plugin_dir_url(__FILE__));

require_once PERSONALIZADOR_PDF_PATH . 'engine/Pdf.php';
require_once PERSONALIZADOR_PDF_PATH . 'engine/Detector.php';
require_once PERSONALIZADOR_PDF_PATH . 'engine/PngWriter.php';
require_once PERSONALIZADOR_PDF_PATH . 'engine/Metadata.php';
require_once PERSONALIZADOR_PDF_PATH . 'engine/Imagen.php';
require_once PERSONALIZADOR_PDF_PATH . 'engine/Overlay.php';
require_once PERSONALIZADOR_PDF_PATH . 'engine/Motor.php';
require_once PERSONALIZADOR_PDF_PATH . 'engine/Compositor.php';
// Spec 037: fachada del cotizador. Se carga siempre (solo define constantes y
// metodos): asi las referencias a `PMU_Cotizador::CONTEXTO` de los hooks de
// pedido nunca dependen del orden en que se toque la fachada.
require_once PERSONALIZADOR_PDF_PATH . 'inc/class-pmu-cotizador.php';

use ExtractCorel\Engine\Detector;
use ExtractCorel\Engine\Compositor;
use ExtractCorel\Engine\Metadata;
use ExtractCorel\Engine\Motor;
use ExtractCorel\Engine\PngWriter;

class Personalizador_PDF_Plugin
{
    private static $instance = null;

    public static function instance()
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct()
    {
        add_action('admin_menu', [$this, 'add_menu']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_assets']);
        add_action('admin_post_personalizador_pdf_subir_pdf', [$this, 'handle_subir_pdf']);
        add_action('admin_post_personalizador_pdf_reanalizar', [$this, 'handle_reanalizar']);
        add_action('admin_post_personalizador_pdf_subir_imagen', [$this, 'handle_subir_imagen']);
        add_action('admin_post_personalizador_pdf_quitar_imagen', [$this, 'handle_quitar_imagen']);
        add_action('admin_post_personalizador_pdf_procesar', [$this, 'handle_procesar']);
        add_action('admin_post_personalizador_pdf_campo', [$this, 'handle_campo_guardar']);
        add_action('admin_post_personalizador_pdf_campo_baja', [$this, 'handle_campo_baja']);
        add_action('admin_post_personalizador_pdf_campo_restaurar', [$this, 'handle_campo_restaurar']);
        // `campo_plantilla` salio en la spec 015 (D10): la estrella dejo de existir.
        add_action('admin_post_personalizador_pdf_campo_duplicar', [$this, 'handle_campo_duplicar']);
        add_action('admin_post_personalizador_pdf_campo_global', [$this, 'handle_campo_global']);
        add_action('admin_post_personalizador_pdf_config', [$this, 'handle_config_guardar']);
        add_action('admin_post_personalizador_pdf_descargar', [$this, 'handle_descargar']);
        add_action('admin_post_personalizador_pdf_ver', [$this, 'handle_ver']);
        add_action('admin_post_personalizador_pdf_borrar', [$this, 'handle_borrar']);
        // spec 032: reemplazo del PDF sin perder la personalizacion.
        add_action('admin_post_personalizador_pdf_reemplazar_preparar', [$this, 'handle_reemplazar_preparar']);
        add_action('admin_post_personalizador_pdf_reemplazar_confirmar', [$this, 'handle_reemplazar_confirmar']);
        add_action('admin_post_personalizador_pdf_reemplazar_recuperar', [$this, 'handle_reemplazar_recuperar']);
        // Spec 004 (T007): fotos de mockup del admin (subida/borrado).
        add_action('admin_post_personalizador_pdf_mockup_subir', [$this, 'handle_mockup_subir']);
        add_action('admin_post_personalizador_pdf_mockup_borrar', [$this, 'handle_mockup_borrar']);
        // Spec 004 (T008): guardado del editor de mockups (solo mockups + omisible).
        add_action('admin_post_personalizador_pdf_mockups', [$this, 'handle_mockups_guardar']);
        // Spec 018: bonus por PDF 0..N (subida/borrado de archivos + guardado).
        add_action('admin_post_personalizador_pdf_bonus_subir', [$this, 'handle_bonus_subir']);
        add_action('admin_post_personalizador_pdf_bonus_borrar', [$this, 'handle_bonus_borrar']);
        add_action('admin_post_personalizador_pdf_bonus_titulo', [$this, 'handle_bonus_titulo']);
        add_action('admin_post_personalizador_pdf_bonus', [$this, 'handle_bonus_guardar']);
        // Pestana "Test": smoke test nativo (WP/Woo reales, sin exec).
        add_action('admin_post_personalizador_pdf_smoke', [$this, 'handle_smoke_test']);
        // Prueba aislada Hostinger -> Cloudflare Tunnel -> PC local.
        add_action('admin_post_personalizador_pdf_conexion_pc', [$this, 'handle_conexion_pc']);
        add_action('admin_post_personalizador_pdf_redimensionar_pc', [$this, 'handle_redimensionar_pc']);
        add_action('admin_post_personalizador_pdf_ia_trabajo_inicio', [$this, 'handle_ia_trabajo_inicio']);
        add_action('admin_post_personalizador_pdf_ia_trabajo_estado', [$this, 'handle_ia_trabajo_estado']);
        add_action('admin_post_personalizador_pdf_ia_trabajo_cancelar', [$this, 'handle_ia_trabajo_cancelar']);
        add_action('admin_post_personalizador_pdf_ia_trabajo_resultado', [$this, 'handle_ia_trabajo_resultado']);
        add_action('personalizador_pdf_ia_trabajo_expirar', [$this, 'expirar_contexto_trabajo_ia_pc'], 10, 2);
        add_action('admin_post_personalizador_pdf_guardar_predeterminados_pc', [$this, 'handle_guardar_predeterminados_pc']);
        add_action('admin_post_personalizador_pdf_ia_config', [$this, 'handle_ia_config_guardar']);
        // Relleno IA del comprador (ficha): mismo tunel PC que el admin, pero con
        // nonce de comprador (`pmu_ia`) en vez de `manage_options`. La disponibilidad
        // se consulta aparte (`pmu_ia_estado`) para mostrar/ocultar el boton.
        add_action('wp_ajax_pmu_ia_estado', [$this, 'handle_ia_estado_comprador']);
        add_action('wp_ajax_nopriv_pmu_ia_estado', [$this, 'handle_ia_estado_comprador']);
        add_action('wp_ajax_pmu_ia_inicio', [$this, 'handle_ia_trabajo_inicio']);
        add_action('wp_ajax_nopriv_pmu_ia_inicio', [$this, 'handle_ia_trabajo_inicio']);
        add_action('wp_ajax_pmu_ia_trabajo_estado', [$this, 'handle_ia_trabajo_estado']);
        add_action('wp_ajax_nopriv_pmu_ia_trabajo_estado', [$this, 'handle_ia_trabajo_estado']);
        add_action('wp_ajax_pmu_ia_trabajo_cancelar', [$this, 'handle_ia_trabajo_cancelar']);
        add_action('wp_ajax_nopriv_pmu_ia_trabajo_cancelar', [$this, 'handle_ia_trabajo_cancelar']);
        add_action('wp_ajax_pmu_ia_trabajo_resultado', [$this, 'handle_ia_trabajo_resultado']);
        add_action('wp_ajax_nopriv_pmu_ia_trabajo_resultado', [$this, 'handle_ia_trabajo_resultado']);

        // Spec 004 (T012): panel del comprador en la ficha del producto.
        // El shortcode expone el mismo panel fuera de Woo (manuales/test).
        add_shortcode('pmu_personalizar', [$this, 'shortcode_panel_render']);
        add_action('wp_enqueue_scripts', [$this, 'assets_ficha_condicional']);
        // Spec 004 (T016): panel del comprador en la ficha real del producto.
        add_action('woocommerce_before_add_to_cart_form', [$this, 'ficha_panel_render']);

        // Spec 004 (T013): vista previa del comprador (AJAX; anonimo permitido).
        add_action('wp_ajax_personalizador_pdf_vista_previa', [$this, 'handle_vista_previa']);
        add_action('wp_ajax_nopriv_personalizador_pdf_vista_previa', [$this, 'handle_vista_previa']);

        // Spec 004 (T014): pool del comprador (PNG del render cliente).
        add_action('wp_ajax_personalizador_pdf_pool', [$this, 'handle_pool_png']);
        add_action('wp_ajax_nopriv_personalizador_pdf_pool', [$this, 'handle_pool_png']);
        // Spec 012 (T022): la foto que sube el comprador al item (el cargador).
        add_action('wp_ajax_personalizador_pdf_subida', [$this, 'handle_subida']);
        add_action('wp_ajax_nopriv_personalizador_pdf_subida', [$this, 'handle_subida']);
        // Spec 012 (T027, FR-036): resolver un id de subida a su URL.
        add_action('wp_ajax_personalizador_pdf_subida_url', [$this, 'handle_subida_url']);
        add_action('wp_ajax_nopriv_personalizador_pdf_subida_url', [$this, 'handle_subida_url']);

        // Spec 004 (T015): ciclo del carrito (validar, promover el draft, etiquetas
        // cliente, cantidad fija 1 y borrado quirurgico al quitar la linea).
        add_filter('woocommerce_add_to_cart_validation', [$this, 'carrito_validar'], 10, 4);
        add_action('woocommerce_add_cart_item_data', [$this, 'carrito_agregar'], 10, 4);
        add_action('woocommerce_add_to_cart', [$this, 'carrito_promover'], 10, 5);
        add_action('woocommerce_get_item_data', [$this, 'carrito_mostrar'], 10, 2);
        add_filter('woocommerce_cart_item_name', [$this, 'carrito_enlace_edicion'], 10, 2);

        // Spec 004 (T022/T023): ciclo del pedido y descarga del PDF final.
        add_action('woocommerce_checkout_create_order_line_item', [$this, 'pedido_item_crear'], 10, 4);
        add_action('woocommerce_order_status_processing', [$this, 'pedido_promover'], 10, 1);
        add_action('woocommerce_order_status_completed', [$this, 'pedido_promover'], 10, 1);
        add_filter('woocommerce_customer_get_downloadable_products', [$this, 'descargas_cliente'], 10, 1);
        add_action('admin_post_personalizador_pdf_item_descargar', [$this, 'handle_item_descargar']);
        add_action('admin_post_nopriv_personalizador_pdf_item_descargar', [$this, 'handle_item_descargar']);
        add_action('admin_post_personalizador_pdf_item_regenerar', [$this, 'handle_item_regenerar']);
        // Spec 030 (D19): endpoint unico de la biblioteca (op=imagen|listar|usos|usar|borrar).
        add_action('admin_post_personalizador_pdf_biblioteca', [$this, 'handle_biblioteca']);
        add_action('admin_post_nopriv_personalizador_pdf_biblioteca', [$this, 'handle_biblioteca']);
        // Spec 037 (C2): endpoint unico del cotizador de stickers.
        add_action('admin_post_pmu_cotizador', [$this, 'handle_cotizador']);
        add_action('admin_post_nopriv_pmu_cotizador', [$this, 'handle_cotizador']);
        // Spec 037 (T027): bloque "Diseno" en el pedido (admin y cliente).
        // Spec 038 (F5h): miniatura del cotizador en el carrito (mockup ya aprobado).
        add_filter('woocommerce_cart_item_name', [$this, 'carrito_miniaturas_hook'], 11, 3);
        // que es el hook que dispara la pantalla de PEDIDOS del admin. El
        // `woocommerce_order_item_meta_end` es de la plantilla del CLIENTE (Mi cuenta):
        // en el admin no existe, y por eso el bloque nunca se pintaba. Dedupe por item.
        add_action('woocommerce_after_order_itemmeta', [$this, 'pedido_item_diseno_html'], 10, 3);
        add_action('woocommerce_order_item_meta_end', [$this, 'pedido_item_diseno_html'], 10, 3);
        // Spec 030 (T035/D3): al loguearse, el `sid` del invitado se anota en su cuenta
        // (`_pmu_sids`): su historial lo sigue en cualquier dispositivo. Nunca al reves.
        add_action('wp_login', [$this, 'vinculo_sid_usuario'], 10, 2);
        // Spec 042: cookies de lectura y camino liviano.
        add_action('template_redirect', [$this, 'media_uid_cookie']);
        add_action('wp_login', [$this, 'media_uid_login'], 10, 2);
        add_action('wp_logout', [$this, 'media_uid_logout']);
        add_filter('woocommerce_guest_session_to_user_id', [$this, 'vinculo_sid_filtro'], 10, 1);
        // Spec 030 (T033/D18): barrido diario del TTL (drafts 24 h; carrito abandonado 30 dias).
        add_action('init', [$this, 'programar_limpieza_ttl']);
        add_action('personalizador_pdf_limpieza_ttl', [$this, 'handle_limpieza_ttl']);
        add_action('woocommerce_remove_cart_item', [$this, 'carrito_quitar']);
        add_filter('woocommerce_quantity_input_min', [$this, 'cantidad_fija'], 10, 2);
        add_filter('woocommerce_quantity_input_max', [$this, 'cantidad_fija'], 10, 2);

        // Buscador de productos Woo para Configuracion tienda (autocompletado AJAX).
        add_action('wp_ajax_personalizador_pdf_buscar_productos', [$this, 'handle_buscar_productos']);

        // Motor de galerias TextMuy (Const. VII): UNICO endpoint
        // action=pmu_uploads con op=listar|alta|baja|editar|sprite|miniatura.
        // Handlers sueltos purgados (Const. VIII).
        // Endpoint PMU Uploads (motor unificado de recursos): Const. VII
        add_action("admin_post_pmu_uploads", [$this, "handle_pmu_uploads"]);
    }

    /* ==================== Rutas y carpetas de datos ==================== */

    /**
     * TODAS las rutas las resuelve el motor PMU_Uploads (Const. II y contrato
     * rutas-pmu.md): el plugin no arma rutas propias ni usa la raiz heredada
     * uploads/personalizador-pdf (la migracion de datos previos vive en US6).
     */

    /* ==================== Motor de galerias (Const. VII) ==================== */

    /** Instancia unica del motor de recursos (clase PMU_Uploads, inc/class-pmu-uploads.php). */
    private function pmu_uploads()
    {
        static $motor = null;
        if ($motor === null) {
            if (!class_exists("PMU_Uploads")) {
                require_once PERSONALIZADOR_PDF_PATH . "inc" . DIRECTORY_SEPARATOR . "class-pmu-uploads.php";
            }
            $motor = new PMU_Uploads();
        }
        return $motor;
    }

    /** Instancia unica de PMU_Media (config/cookies/URLs del camino liviano). */
    private function media()
    {
        static $media = null;
        if ($media === null) {
            if (!class_exists("PMU_Media")) {
                require_once PERSONALIZADOR_PDF_PATH . "inc" . DIRECTORY_SEPARATOR . "class-pmu-media.php";
            }
            $media = new PMU_Media($this->pmu_uploads());
        }
        return $media;
    }

    /** Emite/revalida `pmu_uid` en el front (template_redirect). */
    public function media_uid_cookie()
    {
        if (!function_exists('get_current_user_id')) {
            return;
        }
        $uid = (int)get_current_user_id();
        if ($uid > 0) {
            $this->media()->cookie_uid_emitir($uid);
        }
    }

    /** Emite `pmu_uid` al iniciar sesion. */
    public function media_uid_login($user_login = '', $user = null)
    {
        $uid = is_object($user) && isset($user->ID) ? (int)$user->ID : 0;
        if ($uid <= 0 && function_exists('get_current_user_id')) {
            $uid = (int)get_current_user_id();
        }
        if ($uid > 0) {
            $this->media()->cookie_uid_emitir($uid);
        }
    }

    /** Borra `pmu_uid` al cerrar sesion. */
    public function media_uid_logout()
    {
        $this->media()->cookie_uid_borrar();
    }

    /** true si la cookie de identidad del request corresponde a la ficha. */
    private function media_identidad_presente($media, $uid, $sid)
    {
        $uid = (int)$uid;
        if ($uid > 0) {
            return $media->cookie_uid_valida() === $uid;
        }
        return isset($_COOKIE['pmu_sid'])
            && PMU_Lectura::sid_de_cookie((string)$_COOKIE['pmu_sid']) === (string)$sid;
    }

    /**
     * Expone el motor al arnes de tests (tests/texto_puente.php, fase admin).
     * Solo para CLI de desarrollo; en produccion el motor sigue siendo interno.
     */
    public function motor_para_tests()
    {
        return $this->pmu_uploads();
    }

    /** Expone la fachada del cotizador al arnes (fase `cotizador`). Solo CLI de desarrollo. */
    public function cotizador_para_tests()
    {
        return $this->cotizador();
    }

    /** Sesion del comprador (PMU_Sesion, inc/class-pmu-sesion.php) sobre el motor unico. */
    private function sesion()
    {
        if (!class_exists('PMU_Sesion')) {
            require_once PERSONALIZADOR_PDF_PATH . 'inc' . DIRECTORY_SEPARATOR . 'class-pmu-sesion.php';
        }
        return new PMU_Sesion($this->pmu_uploads());
    }

    /**
     * Fachada del cotizador de stickers (spec 037, D5/R2): `inc/class-pmu-cotizador.php`.
     *
     * Un solo objeto por request; delega en `PMU_Sesion`/`PMU_Uploads` (un dueno por
     * dato, §II) y concentra el contrato del puente en un archivo verificable.
     */
    private function cotizador()
    {
        static $cot = null;
        if ($cot === null) {
            if (!class_exists('PMU_Cotizador')) {
                require_once PERSONALIZADOR_PDF_PATH . 'inc' . DIRECTORY_SEPARATOR . 'class-pmu-cotizador.php';
            }
            $cot = new PMU_Cotizador($this->pmu_uploads(), $this->sesion());
        }
        return $cot;
    }

    /**
     * Endpoint unico del cotizador (spec 037, C2): `admin_post_pmu_cotizador`.
     * `op=listar|guardar|favorito|borrar|historial|imagen`; responde JSON.
     */
    public function handle_cotizador()
    {
        $this->cotizador()->handle();
    }

    /** Spec 030 (T033/D18): agendar el barrido diario del TTL (una sola vez). */
    public function programar_limpieza_ttl()
    {
        if (!function_exists('wp_next_scheduled') || !function_exists('wp_schedule_event')) {
            return;
        }
        if (!wp_next_scheduled('personalizador_pdf_limpieza_ttl')) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', 'personalizador_pdf_limpieza_ttl');
        }
    }

    /** Corre el barrido (hook del cron): drafts 24 h + carrito abandonado 30 dias (D26). */
    public function handle_limpieza_ttl()
    {
        try {
            $this->sesion()->limpiar_ttl(24, 720);
        } catch (\Throwable $e) {
            // Un fallo de limpieza nunca tumba el cron.
        }
    }

    public function handle_pmu_uploads()
    {
        if (!current_user_can("manage_options")) {
            wp_send_json_error("motor:capacidad:invalida");
        }
        if (!isset($_POST["op"])) {
            wp_send_json_error("motor:op:falta");
        }
        $this->pmu_uploads()->handle_request();
    }

    /** Nombre del producto: saneado (minusculas) para carpeta, PDF y dataset. */
    private function nombre_de($archivo)
    {
        return $this->pmu_uploads()->nombre_seguro(Metadata::nombreDesdeArchivo($archivo), 'nombre');
    }

    /** Archivo del producto: uploads/pmu/pdfs/{nombre}/{nombre}.pdf */
    private function ruta_pdf($archivo)
    {
        return $this->pmu_uploads()->ruta_pdf($this->nombre_de($archivo));
    }

    /** Carpeta del producto (creada si falta; exige ser escribible). */
    private function dir_producto($nombre)
    {
        return $this->pmu_uploads()->dir_pdf($nombre, true);
    }


    /** Imagenes aplicadas del panel: uploads/pmu/tmp/muestras/{pdf}/ (crea si falta). */
    private function dir_imagenes($nombre)
    {
        return $this->pmu_uploads()->dir_tmp_muestras($nombre, true);
    }

    /** Carpeta de muestras del panel (alias de dir_imagenes). */
    private function dir_muestras($nombre)
    {
        return $this->dir_imagenes($nombre);
    }

    /** Salida de muestra: uploads/pmu/tmp/muestras/{pdf}/{pdf}_procesado.pdf */
    private function ruta_salida($nombre)
    {
        return $this->pmu_uploads()->ruta_salida_tmp($nombre);
    }

    /** Grupo del dataset por id (o null si no existe). */
    private function grupo_de($nombre, $id)
    {
        $vista = $this->vista_grupos($nombre);
        if (!$vista) {
            return null;
        }
        foreach ((array)($vista['grupos'] ?? []) as $g) {
            if (isset($g['id']) && $g['id'] === $id) {
                return $g;
            }
        }
        return null;
    }

    /**
     * Persiste la personalizacion de un grupo (plan 008: escribe el mapeo en
     * config.json placeholders[id], nunca el analisis). -- T017 (migrado 008)
     * Modo 'texto': value = texto saneado, preset = slug, tipo = 'texto'.
     * Modo 'limpiar': quita el mapeo del grupo.
     */
    private function guardar_personalizacion($nombre, $id, $modo, $value = null, $preset = null)
    {
        $analisis = $this->analisis_de($nombre);
        if (!$analisis) {
            throw new \RuntimeException('Este PDF no tiene datos analizados. Usa "Re-analizar".');
        }
        $encontrado = false;
        foreach ((array)($analisis['grupos'] ?? []) as $g) {
            if (isset($g['id']) && $g['id'] === $id) {
                $encontrado = true;
                break;
            }
        }
        if (!$encontrado) {
            throw new \RuntimeException('Grupo inexistente en el analisis actual. Re-analiza el PDF.');
        }
        $config = $this->config_de($nombre);
        $mapa = isset($config['placeholders']) && is_array($config['placeholders'])
            ? $config['placeholders'] : [];
        if ($modo === 'texto') {
            $mapa[$id] = [
                'tipo' => 'texto',
                'preset' => (string)$preset,
                'value' => $this->limitar_texto((string)$value),
                'settings' => isset($mapa[$id]['settings']) ? (string)$mapa[$id]['settings'] : '',
            ];
        } else {
            unset($mapa[$id]);
        }
        $config['placeholders'] = $mapa;
        if (!$this->pmu_uploads()->guardar_config($nombre, $config)) {
            throw new \RuntimeException('No se pudo guardar la configuracion del grupo.');
        }
    }

    /**
     * PDFs subidos: carpetas pdfs/{nombre}/{nombre}.pdf. Los .pdf sueltos
     * (fixture muestra.pdf) no son productos y se omiten (research D9).
     */
    private function pdfs_subidos()
    {
        $dir = $this->pmu_uploads()->dir_ambito('pdfs');
        $out = [];
        foreach ((array)glob($dir . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) as $carpeta) {
            $nombre = basename($carpeta);
            if (is_file($carpeta . DIRECTORY_SEPARATOR . $nombre . '.pdf')) {
                $out[] = $nombre . '.pdf';
            }
        }
        sort($out, SORT_NATURAL | SORT_FLAG_CASE);
        return $out;
    }

    /** Imagenes cargadas de un PDF: id (color hex sin '#') => ruta. */
    private function imagenes_de($nombre)
    {
        $dir = $this->dir_imagenes($nombre);
        $base = [];
        $listas = [];
        foreach ((array)glob($dir . DIRECTORY_SEPARATOR . '*.*') as $ruta) {
            $arch = pathinfo($ruta, PATHINFO_FILENAME);
            // Variante por instancia: {gid}-{n} (spec 049, aditivo).
            if (preg_match('/^([0-9A-Fa-f]{6})-(\d+)$/', $arch, $m)) {
                $listas[strtoupper($m[1])][(int)$m[2]] = $ruta;
                continue;
            }
            $id = strtoupper($arch);
            if (preg_match('/^[0-9A-F]{6}$/', $id)) {
                $base[$id] = $ruta;
            }
        }
        $out = $base;
        foreach ($listas as $id => $mapa) {
            ksort($mapa);
            $rutas = array_values($mapa);
            $out[$id] = isset($base[$id]) ? array_merge([$base[$id]], $rutas) : $rutas;
        }
        ksort($out);
        return $out;
    }

    /**
     * Fotos de mockup del PDF: archivo => URL publica
     * (uploads/pmu/pdfs/{nombre}/mockups/). Sin catalogo: datos del producto.
     */
    public function mockup_fotos_lista($nombre)
    {
        $motor = $this->pmu_uploads();
        $out = [];
        // Spec 036 (T014/T015): el bitmap APLANADO de un mockup (`{mockup_id}.webp`)
        // no es una foto del admin: se excluye de esta lista.
        $aplanados = $this->aplanados_mockups($nombre);
        try {
            $dir = $motor->dir_mockups($nombre);
        } catch (\Throwable $e) {
            return $out;
        }
        if (!is_dir($dir)) {
            return $out;
        }
        $base = $motor->url_ambito('pdfs') . rawurlencode($motor->nombre_seguro($nombre, 'mockup_fotos')) . '/mockups/';
        foreach ((array)glob($dir . DIRECTORY_SEPARATOR . '*.*') as $ruta) {
            $ext = strtolower(pathinfo($ruta, PATHINFO_EXTENSION));
            if (!in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'webp'], true)) {
                continue;
            }
            $file = basename($ruta);
            if (isset($aplanados[$file])) {
                continue;
            }
            $out[$file] = $base . rawurlencode($file);
        }
        ksort($out);
        return $out;
    }

    private function aplanados_mockups($nombre)
    {
        $out = [];
        $motor = $this->pmu_uploads();
        try {
            $config = $motor->leer_config($nombre);
        } catch (\Throwable $e) {
            return $out;
        }
        $ids = [];
        foreach ((array)(isset($config['mockups']) ? $config['mockups'] : []) as $m) {
            if (!is_array($m) || !isset($m['id'])) {
                continue;
            }
            try {
                $ids[] = $motor->nombre_seguro((string)$m['id'], 'aplanados_mockups');
            } catch (\Throwable $e) {
                continue;
            }
        }
        if (!$ids) {
            return $out;
        }
        try {
            $nombre_seg = $motor->nombre_seguro($nombre, 'aplanados_mockups');
            $dir = $motor->dir_mockups($nombre_seg);
        } catch (\Throwable $e) {
            return $out;
        }
        if (!is_dir($dir)) {
            return $out;
        }
        $base = $motor->url_ambito('pdfs') . rawurlencode($nombre_seg) . '/mockups/';
        foreach ($ids as $id) {
            $file = $id . '.webp';
            if (is_file($dir . DIRECTORY_SEPARATOR . $file)) {
                $out[$file] = $base . rawurlencode($file);
            }
            // Enmienda D13 (spec 036): el frente (marco con alfa) es un 2do bitmap.
            $frente = $id . '-frente.webp';
            if (is_file($dir . DIRECTORY_SEPARATOR . $frente)) {
                $out[$frente] = $base . rawurlencode($frente);
            }
        }
        return $out;
    }

    /**
     * Mockups de la ficha con la URL de su bitmap APLANADO (spec 036, T015/D10).
     * Ausente (`null`) = todavia no se regenero: el cliente cae a la composicion
     * por capas (la vista no se rompe) y la consola lo regenera al guardar.
     * No se persiste: `aplanado` es DERIVADO (el normalizador lo descarta).
     */
    private function mockups_con_aplanado($nombre, $config)
    {
        $mockups = isset($config['mockups']) ? array_values((array)$config['mockups']) : [];
        if (!$mockups) {
            return $mockups;
        }
        $aplanados = $this->aplanados_mockups($nombre);
        foreach ($mockups as $i => $m) {
            if (!is_array($m)) {
                continue;
            }
            $file = (isset($m['id']) ? (string)$m['id'] : '') . '.webp';
            $mockups[$i]['aplanado'] = isset($aplanados[$file]) ? $aplanados[$file] : null;
            // Enmienda D13: bitmap del frente (marco con alfa), opcional.
            $fileFrente = (isset($m['id']) ? (string)$m['id'] : '') . '-frente.webp';
            $mockups[$i]['frente'] = isset($aplanados[$fileFrente]) ? $aplanados[$fileFrente] : null;
        }
        return $mockups;
    }

    /* ==================== Woo: asociacion producto <-> PDF (spec 004, T010) ==================== */

    /**
     * Panel del comprador en la ficha (spec 004, T012/T016). Wrappers:
     * - Shortcode `[pmu_personalizar pdf="slug"]` -> `shortcode_panel_render()`
     *   (HTML real; tambien sirve fuera de Woo en manuales).
     * - Ficha Woo: `ficha_panel_render()` en `woocommerce_before_add_to_cart_form`
     *   con el PDF vinculado por `_pmu_pdf_slug` (canonico).
     * `shortcode_panel()` queda como API de DATOS (tests/manuales).
     */
    public function shortcode_panel($atributos = [])
    {
        $pdf = isset($atributos['pdf']) ? $this->pmu_uploads()->nombre_seguro((string)$atributos['pdf'], 'panel') : '';
        return $this->panel_ficha($pdf);
    }

    /** HTML del panel de ficha (datos o '' si el PDF no es ofrecible). */
    public function shortcode_panel_render($atributos = [])
    {
        $pdf = isset($atributos['pdf']) ? $this->pmu_uploads()->nombre_seguro((string)$atributos['pdf'], 'panel') : '';
        return $this->panel_ficha_html($pdf);
    }

    /** Hook Woo: panel en la ficha del producto (nada si no hay PDF vinculado). */
    public function ficha_panel_render()
    {
        $producto = function_exists('wc_get_product') ? wc_get_product(get_the_ID()) : null;
        $pid = $producto && method_exists($producto, 'get_id') ? (int)$producto->get_id() : 0;
        echo $this->panel_ficha_html('', $pid);
    }

    /**
     * Declarados por el navegador (spec 005, T009).
     * null = no llegó el campo; [] = el navegador declaró una lista vacía.
     * La distinción es necesaria para que una lista vacía no vuelva al modo 004.
     */
    private function pdfs_declarados()
    {
        if (!array_key_exists('pmu_pdfs', $_POST)) {
            return null;
        }
        $crudo = $_POST['pmu_pdfs'];
        if (is_string($crudo)) {
            $dec = json_decode(wp_unslash($crudo), true);
        } elseif (is_array($crudo)) {
            $dec = $crudo;
        } else {
            $dec = [];
        }
        return is_array($dec) ? array_values($dec) : [];
    }

    /**
     * Datos de los campos elegidos para el JS de la ficha: dict por campo
     * (tupla de 10 slots -> claves nombradas; el JS monta el HTML/CSS/script).
     */
    public function campos_panel(array $elegidos)
    {
        $out = [];
        foreach ($elegidos as $cid => $c) {
            $d = $c['datos'];
            $cuerpo = (string) $c['htm'];
            $estilo = (string) $c['css'];
            $guion = (string) $c['js'];
            // Spec 020 (D1): `protegido` ya no existe (la feature se elimino con su
            // checkbox): todo campo del catalogo viaja a la ficha.
            $out[] = [
                'id' => (int)$cid,
                'nombre' => (string)$d['nombre'],
                'titulo_cliente' => (string)$d['titulo_cliente'],
                'htm' => $cuerpo,
                'css' => $estilo,
                'js' => $guion,
                // Guia del cargador: envoltura por defecto del grupo asociado
                // en este PDF (opcion b). Solo lectura; el corte real lo hace
                // el clip del PDF, esto es la pista visual del comprador.
                'envoltura' => isset($c['envoltura']) && is_array($c['envoltura']) ? $c['envoltura'] : null,
                // Spec 019 (FR-001): tamano del grupo base de ESTE PDF, para que la
                // ranura pueda adaptarse (`phsize: 1|2`). null = el campo no tiene
                // envoltura asociada en este PDF (la ranura usa sus w/h).
                'grupo_gid' => isset($c['envoltura_gid']) ? (string)$c['envoltura_gid'] : null,
                'grupo_w' => isset($c['grupo_w']) ? (int)$c['grupo_w'] : null,
                'grupo_h' => isset($c['grupo_h']) ? (int)$c['grupo_h'] : null,
                // Relleno IA (inpainting): opt-in del campo + motor por defecto.
                'relleno_ia' => !empty($d['relleno_ia']),
                'ia_motor' => isset($d['ia_motor']) ? (string)$d['ia_motor'] : 'mat',
            ];
        }
        return $out;
    }

    /**
     * HTML del panel + `PMU_FICHA` para `assets/tienda.js` (T016 + spec 005). Sin
     * PDF ofrecible devuelve ''. Con `$product_id` usa la LISTA de asociaciones
     * del producto (con su validez/mensaje/bloqueo); sin el, el PDF unico del
     * shortcode. Imprime una sola vez por request (hook + shortcode). En edicion
     * (`?pmu_item_key=`) precarga los valores del manifest vigente.
     */
    public function panel_ficha_html($pdf = '', $product_id = 0)
    {
        static $impreso = false;
        $product_id = (int)$product_id;
        $panel = $product_id > 0 ? $this->panel_producto($product_id) : false;
        if (!$panel) {
            $uno = $this->panel_ficha($pdf);
            if (!$uno) {
                return '';
            }
            $panel = [
                'pdfs' => [[
                    'pdf' => $uno['pdf'],
                    'validez' => '',
                    'mensaje_html' => '',
                    'bloquear' => false,
                    'campos_ids' => array_map('intval', array_keys($uno['campos'])),
                    'preview_omisible' => !empty($uno['preview_omisible']),
                ]],
                'campos' => $uno['campos'],
                'preview_omisible' => !empty($uno['preview_omisible']),
            ];
        }
        if ($impreso) {
            return '';
        }
        $impreso = true;
        $this->assets_ficha(count($panel['campos']));
        $slugs = [];
        foreach ($panel['pdfs'] as $asoc) {
            $slugs[] = (string)$asoc['pdf'];
        }
        $camposPanel = $this->campos_panel($panel['campos']);
        $valores = [];
        $urls = []; // mapa id -> url (spec 030, D23)
        $urlsRespaldo = []; // spec 042: URL actual por id (fallback de imagen)
        $recetas = []; // spec 049: recetas del item (id -> params v2) para que la miniatura abra con SU receta tras F5
        $itemEdicion = '';
        $sid = '';
        $identidadHash = '';
        $revision = '';
        $rapido = '';
        try {
            $sesion = $this->sesion();
            $sid = $sesion->sid_actual();
            // Spec 042: camino liviano + metadatos para la ficha.
            $media = $this->media();
            $media->config_crear();
            $uid = (int)get_current_user_id();
            $identidadHash = $media->identidad($uid, $sid);
            $revision = $media->revision($uid, $sid);
            $rapido = $media->habilitado() ? $media->url_lista() : '';
            $pedido = isset($_GET['pmu_item_key']) ? sanitize_text_field(wp_unslash((string)$_GET['pmu_item_key'])) : '';
            $manifest = $pedido !== '' ? $sesion->leer_manifest($sid, $pedido) : null;
            if (is_array($manifest)
                && array_intersect($slugs, array_map('strval', (array)($manifest['pdfs'] ?? [])))) {
                $itemEdicion = $pedido;
                $valores = (array)($manifest['valores'] ?? []);
                foreach ((array)($manifest['subidas'] ?? []) as $filaSub) {
                    if (is_array($filaSub) && isset($filaSub['id'])) {
                        $idSub = (string)$filaSub['id'];
                        // spec 049: receta del item por id (el Motor no la usa; el cliente la
                        // siembra para que la miniatura abra con SU receta tras F5).
                        if (isset($filaSub['params']) && is_array($filaSub['params']) && $filaSub['params']) {
                            $recetas[$idSub] = $filaSub['params'];
                        }
                        // Spec 042: solo las filas originales usan el camino liviano
                        // (su archivo vive en la carpeta de identidad). El resto sigue
                        // por el endpoint actual, que resuelve el item.
                        $esOriginal = ((string)($filaSub['origen'] ?? '') === 'original');
                        $rapida = ($rapido !== '' && $esOriginal
                            && $this->media_identidad_presente($media, $uid, $sid));
                        $urls[$idSub] = $rapida
                            ? $media->url_imagen($idSub, $identidadHash)
                            : $this->url_biblioteca_imagen($pedido, $idSub);
                        if ($rapida) {
                            $urlsRespaldo[$idSub] = $this->url_biblioteca_imagen($pedido, $idSub);
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            $itemEdicion = '';
        }
        wp_localize_script('personalizador-pdf-tienda', 'PMU_FICHA', [
            'pdf' => $slugs[0],
            'pdfs' => $panel['pdfs'],
            'producto' => $product_id,
            'admin' => function_exists('current_user_can') ? current_user_can('manage_options') : false,
            'campos' => $camposPanel,
            'preview_omisible' => !empty($panel['preview_omisible']),
            'valores' => $valores,
            'urls' => $urls,
            'urls_respaldo' => $urlsRespaldo,
            // spec 049: recetas del item por id (sobreviven F5; solo las usa el cliente).
            'recetas' => $recetas,
            // Spec 030 (T015/D14/D19): endpoint de la biblioteca (admin-post + nonce de la
            // vista previa). Se publica ACA para que el modulo NO dependa del orden de carga:
            // antes leia `PMU_TIENDA`, que todavia no existia cuando el modulo se cargaba.
            'biblioteca' => [
                'endpoint' => admin_url('admin-post.php'),
                'nonce' => wp_create_nonce('personalizador_pdf_vista_previa'),
                // Spec 042: camino liviano y metadatos para que la reapertura no
                // haga ninguna solicitud si la revision/identidad coinciden.
                'rapido' => $rapido,
                'revision' => $revision,
                'identidad' => $identidadHash,
            ],
            // Spec 035 (§3.5): en re-edicion, las vistas que el comprador ya MIRO. Con esto
            // la marca sobrevive el cambio de clave (`draft-{uuid}` -> `cart_item_key`)
            // sin volver a exigir lo que ya reviso. Se lee el manifest SIN instanciar
            // `PMU_Sesion` (la ficha no instancia nada: ver el comentario de abajo).
            'sesion' => $itemEdicion !== '' ? [
                'sid' => $sid,
                'item_key' => $itemEdicion,
                'vistos' => $this->vistos_de_item($sid, $itemEdicion),
            ] : null,
            // Spec 026 (D3): el cliente solo envia **WebP** si el servidor puede
            // leerlo (GD con `imagecreatefromwebp`); si no, el Motor no podria
            // decodificarlo y el PDF saldria ilegible. La clase se carga aqui
            // (no via `sesion()`: no queremos instanciar nada en la ficha).
            'webp_soportado' => call_user_func(function () {
                if (!class_exists('PMU_Sesion', false)) {
                    require_once __DIR__ . '/inc/class-pmu-sesion.php';
                }
                return PMU_Sesion::servidor_lee_webp();
            }),
            // Relleno IA (inpainting MAT) del comprador: puente al tunel PC con
            // nonce de comprador. El boton solo se muestra si el campo lo habilita
            // (relleno_ia) y `pmu_ia_estado` confirma disponibilidad.
            'ia' => [
                'ajaxUrl' => admin_url('admin-ajax.php'),
                'nonce' => wp_create_nonce('pmu_ia'),
            ],
        ]);
        $html = '<div class="pmu-panel" data-pmu-panel data-pdf="' . esc_attr($slugs[0]) . '">';
        $html .= '<p class="pmu-panel-titulo"><strong>Personaliza tu diseno</strong></p>';
        $html .= '<p class="pmu-panel-ayuda">Completa los campos: la vista previa aparece sola antes de comprar.</p>';
        if ($itemEdicion !== '') {
            $html .= '<p class="pmu-panel-edicion">Estas editando tu personalizacion guardada: la vista previa se regenerara solo donde cambiaste algo.</p>';
        }
        $html .= '</div>';
        return $html;
    }

    /** Datos del panel de ficha para un PDF (false si el PDF no es ofrecible). */
    /**
     * Spec 019 (F2): la guia de envoltura de un campo se **DEDUCE** cuando el
     * admin no la forzo. Criterios, en orden:
     *
     *   1. **CABLEADO**: el hueco de un grupo CON envoltura referencia `[campoN]`
     *      (en `value` o `settings`): ese campo hereda la forma de ese grupo. Es
     *      la deduccion fuerte, porque el cableado ya dice a que grupo va el campo.
     *   2. **UNICO**: si el PDF tiene UN solo grupo con envoltura y el campo
     *      declara tipo `imagen`, se usa ese (no hay ambiguedad posible).
     *
     * Devuelve `[campo_id => gid]`. Lo que el admin eligio en "Envoltura del
     * cargador" (`config.json:campos_envoltura`) **siempre gana** sobre esto.
     */
    public function campos_envoltura_deducida($nombre)
    {
        $mapa = [];
        $env = $this->pmu_uploads()->leer_json($this->pmu_uploads()->ruta_envolturas($nombre));
        $conEnv = [];
        foreach ((array)($env['grupos'] ?? []) as $gid => $g) {
            if (is_array($g) && !empty($g['formas'])) {
                $conEnv[(string)$gid] = true;
            }
        }
        if (!$conEnv) {
            return $mapa;
        }
        $config = $this->config_de($nombre);
        // 1) cableado del hueco -> campo.
        foreach ((array)($config['placeholders'] ?? []) as $gid => $m) {
            $gid = (string)$gid;
            if (!isset($conEnv[$gid]) || !is_array($m)) {
                continue;
            }
            foreach (['value', 'settings'] as $destino) {
                $txt = isset($m[$destino]) ? (string)$m[$destino] : '';
                if (!preg_match_all('/\[campo(\d+)\]/', $txt, $mm)) {
                    continue;
                }
                foreach ($mm[1] as $crudo) {
                    $cid = (int)$crudo;
                    if ($cid > 0 && !isset($mapa[$cid])) {
                        $mapa[$cid] = $gid;
                    }
                }
            }
        }
        // 2) un solo grupo con envoltura + campo de tipo imagen sin cablear.
        if (count($conEnv) === 1) {
            $unico = (string)array_key_first($conEnv);
            $tipos = [];
            foreach ($this->pmu_uploads()->campo_listar() as $cid => $c) {
                $tipos[(int)$cid] = isset($c['tipo']) ? (string)$c['tipo'] : '';
            }
            foreach ((array)($config['campos_ids'] ?? []) as $cid) {
                $cid = (int)$cid;
                if ($cid > 0 && !isset($mapa[$cid]) && ($tipos[$cid] ?? '') === 'imagen') {
                    $mapa[$cid] = $unico;
                }
            }
        }
        return $mapa;
    }

    public function panel_ficha($pdf)
    {
        try {
            $nombre = $this->pmu_uploads()->nombre_seguro($pdf, 'panel');
        } catch (\Throwable $e) {
            return false;
        }
        $config = $this->config_de($nombre);
        if (empty($config['activo'])) {
            return false;
        }
        $analisis = $this->analisis_de($nombre);
        if (!$analisis || empty($analisis['grupos'])) {
            return false;
        }
        // Spec 012 (T024): se leen las filas **v2** (`datos` + codigo), no el
        // adaptador de tupla v1, porque el `cargador` vive en `datos` y la tupla
        // no lo transportaba: el comprador veia el campo sin sus ranuras.
        // `campo_listar()` ya excluye los dados de baja.
        $campos = $this->pmu_uploads()->campo_listar();
        $elegidos = [];
        // Envoltura del cargador: la guia se DEDUCE del cableado del hueco (spec 019
        // F2). Ya no hay override manual: `config.json:campos_envoltura` dejo de
        // usarse (la clave muerta se borra en la spec 020).
        $campos_env_auto = $this->campos_envoltura_deducida($nombre);
        foreach ((array)($config['campos_ids'] ?? []) as $cid) {
            $cid = (int)$cid;
            if (!isset($campos[$cid])) {
                continue;
            }
            $fila = $campos[$cid];
            $gid = isset($campos_env_auto[$cid]) ? (string)$campos_env_auto[$cid] : '';
            if ($gid !== '') {
                $def = $this->pmu_uploads()->envoltura_defecto($nombre, $gid);
                if (!empty($def['envoltura'])) {
                    $fila['envoltura'] = $def['envoltura'];
                    $fila['envoltura_gid'] = $gid;
                    // Spec 019 (FR-001): el tamano del grupo base viaja al navegador
                    // para que la ranura pueda adaptarse (`phsize`). El dato ya esta
                    // en analisis.json, donde `grupos` es una LISTA (no un dict):
                    // se busca por `id`. Sin grupo no se publica nada.
                    $g = null;
                    foreach ((array)($analisis['grupos'] ?? []) as $gg) {
                        if (isset($gg['id']) && (string)$gg['id'] === $gid) {
                            $g = $gg;
                            break;
                        }
                    }
                    if ($g !== null) {
                        $fila['grupo_w'] = (int)($g['w'] ?? 0);
                        $fila['grupo_h'] = (int)($g['h'] ?? 0);
                    }
                }
            }
            $elegidos[$cid] = $fila;
        }
        return [
            'pdf' => $nombre,
            'campos' => $elegidos,
            'placeholders' => isset($config['placeholders']) ? (array)$config['placeholders'] : [],
            'mockups' => $this->mockups_con_aplanado($nombre, $config),
            'preview_omisible' => !empty($config['preview_omisible']),
        ];
    }

    /**
     * Configuracion tienda de una asociacion PDF x producto (spec 005): los
     * cuatro campos del contrato con los defaults del data-model (sin entrada
     * en `tienda{pid}` = `{activo: true}`).
     */
    private function tienda_de($pdf, $product_id)
    {
        $base = ['activo' => true, 'validez' => '', 'mensaje_html' => '', 'bloquear' => false];
        $config = $this->config_de($pdf);
        if (!is_array($config) || !isset($config['tienda']) || !is_array($config['tienda'])) {
            return $base;
        }
        $clave = (string)(int)$product_id;
        if (!isset($config['tienda'][$clave]) || !is_array($config['tienda'][$clave])) {
            return $base;
        }
        $t = $config['tienda'][$clave];
        return [
            'activo' => !array_key_exists('activo', $t) ? true : !empty($t['activo']),
            'validez' => isset($t['validez']) ? (string)$t['validez'] : '',
            'mensaje_html' => isset($t['mensaje_html']) ? (string)$t['mensaje_html'] : '',
            'bloquear' => !empty($t['bloquear']),
        ];
    }

    /**
     * Panel de ficha del PRODUCTO (spec 005, FR-1.3): resuelve la LISTA de PDFs
     * asociados (orden alfabetico, el mismo de la consola) con su validez/
     * mensaje/bloqueo y la union deduplicada de campos (research D4: los campos
     * de PDFs inelegibles siguen visibles). `false` si no queda ningun PDF
     * ofrecible. `preview_omisible` = true solo si TODOS lo son (T019).
     */
    public function panel_producto($product_id)
    {
        $product_id = (int)$product_id;
        if ($product_id < 1) {
            return false;
        }
        $slugs = $this->producto_pdf_slugs($product_id);
        sort($slugs, SORT_NATURAL | SORT_FLAG_CASE);
        $pdfs = [];
        $campos = [];
        $omisible = true;
        foreach ($slugs as $nombre) {
            $panel = $this->panel_ficha($nombre);
            if (!$panel) {
                continue;
            }
            $tie = $this->tienda_de($nombre, $product_id);
            if (empty($tie['activo'])) {
                continue; // inactivo para este producto: no existe en la ficha
            }
            $pdfs[] = [
                'pdf' => $nombre,
                'validez' => $tie['validez'],
                'mensaje_html' => $tie['mensaje_html'],
                'bloquear' => $tie['bloquear'],
                'campos_ids' => array_map('intval', array_keys($panel['campos'])),
                'preview_omisible' => !empty($panel['preview_omisible']),
            ];
            if (empty($panel['preview_omisible'])) {
                $omisible = false;
            }
            foreach ($panel['campos'] as $cid => $c) {
                $campos[(int)$cid] = $c;
            }
        }
        if (!$pdfs) {
            return false;
        }
        return ['pdfs' => $pdfs, 'campos' => $campos, 'preview_omisible' => $omisible];
    }

    /**
     * Enqueue condicional (T016, riesgo 7): los assets del comprador solo
     * cargan en la ficha de producto (o cuando el shortcode los pide). Antes
     * se encolaban en TODO el front.
     */
    public function assets_ficha_condicional()
    {
        if (function_exists('is_product') && is_product()) {
            $this->assets_ficha($this->campos_de_la_consulta());
        }
    }

    /**
     * Cantos de campos que tiene el producto de la consulta actual (spec 012,
     * FR-025). Se resuelve en `wp_enqueue_scripts`, que corre ANTES de que el
     * panel se pinte: sin esto, el global se decidiria tarde y nunca se
     * inyectaria en una ficha de producto. 0 = sin campos (no se carga nada).
     */
    private function campos_de_la_consulta()
    {
        if (!function_exists('get_queried_object_id')) {
            return 0;
        }
        $panel = $this->panel_producto((int) get_queried_object_id());
        return is_array($panel) && isset($panel['campos']) ? count($panel['campos']) : 0;
    }

    /**
     * Assets de la ficha (spec 004, T012): tienda.js + selector-pmu + puente.
     *
     * `$n_campos` = cuantos campos tiene el panel de ESTA pagina. Es lo que
     * decide si se carga el CSS/JS global (FR-025: con >=1 campo se carga, en
     * una ficha sin campos no se carga nada). `null` = no se sabe todavia, y
     * entonces el global no se carga. Se resuelve antes de pintar el panel:
     * `panel_ficha_html()` lo pasa cuando conoce el panel, y
     * `assets_ficha_condicional()` lo resuelve desde el producto consultado.
     */
    public function assets_ficha($n_campos = null)
    {
        static $listo = false;
        if ($listo) {
            return;
        }
        $listo = true;
        // Nucleo de composicion del mockup (spec 011, R1): la ficha compone con
        // la MISMA funcion que el editor del admin. Se encola antes que
        // selector-pmu/tienda, que dependen de PMUMockup.
        wp_enqueue_script(
            'personalizador-pdf-mockup-render',
            PERSONALIZADOR_PDF_URL . 'assets/mockup-render.js',
            [],
            PERSONALIZADOR_PDF_VERSION,
            true
        );
        // Spec 044: helpers Puros de receta (objetivo/delta) compartidos por el
        // cargador y el selector (antes estaban duplicados).
        wp_enqueue_script(
            'personalizador-pdf-receta-objetivo',
            PERSONALIZADOR_PDF_URL . 'assets/receta-objetivo.js',
            [],
            PERSONALIZADOR_PDF_VERSION,
            true
        );
        // Spec 021: el recorte lo hace el propio selector con Canvas 2D (3 modos,
        // margen del 10% y doble guia). Cropper.js se retiro: era el motor de la
        // spec 016 y quedo sin uso (42 KB menos por ficha).
        wp_enqueue_script(
            'personalizador-pdf-selector',
            PERSONALIZADOR_PDF_URL . 'assets/selector-pmu.js',
            ['personalizador-pdf-receta-objetivo'],
            PERSONALIZADOR_PDF_VERSION,
            true
        );
        // Modulo de montaje de campos (spec 012, T009): lo consume la ficha y el preview.
        wp_enqueue_script(
            'personalizador-pdf-campo-montar',
            PERSONALIZADOR_PDF_URL . 'assets/campo-montar.js',
            [],
            PERSONALIZADOR_PDF_VERSION,
            true
        );
        // Spec 030 (D28): visor fullscreen COMPARTIDO (ranura + biblioteca). Se encola
        // Spec 030 (T011): biblioteca del comprador (copia en localStorage + tira).
        wp_enqueue_script(
            'personalizador-pdf-biblioteca',
            PERSONALIZADOR_PDF_URL . 'assets/biblioteca-pmu.js',
            ['personalizador-pdf-visor'],
            PERSONALIZADOR_PDF_VERSION,
            true
        );
        // Spec 030 (D28): visor fullscreen COMPARTIDO (ranura + biblioteca). Se encola
        // antes del cargador, que ahora lo usa en vez de su visor propio.
        wp_enqueue_script(
            'personalizador-pdf-visor',
            PERSONALIZADOR_PDF_URL . 'assets/visor-pmu.js',
            [],
            PERSONALIZADOR_PDF_VERSION,
            true
        );        // Spec 012 (T024): cargador de imagenes del comprador. Va antes que tienda.js,
        // que lo usa al montar los campos que traen `cargador`.
        wp_enqueue_script(
            'personalizador-pdf-cargador',
            PERSONALIZADOR_PDF_URL . 'assets/cargador-pmu.js',
            ['personalizador-pdf-visor', 'personalizador-pdf-receta-objetivo'],
            PERSONALIZADOR_PDF_VERSION,
            true
        );
        wp_enqueue_script(
            'personalizador-pdf-tienda',
            PERSONALIZADOR_PDF_URL . 'assets/tienda.js',
            ['personalizador-pdf-mockup-render', 'personalizador-pdf-selector',
                'personalizador-pdf-campo-montar', 'personalizador-pdf-cargador'],
            PERSONALIZADOR_PDF_VERSION,
            true
        );
        wp_localize_script('personalizador-pdf-tienda', 'PMU_TIENDA', [
            'version' => PERSONALIZADOR_PDF_VERSION,
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'postUrl' => admin_url('admin-post.php'),
            'nonceVistaPrevia' => wp_create_nonce('personalizador_pdf_vista_previa'),
            'renderCoreUrl' => PERSONALIZADOR_PDF_URL . 'modules/textmuy/render-core.html',
            'puente' => $this->puente_textmuy()['puente'],
        ]);

        // CSS/JS global del plugin (spec 012, T019, D6/FR-025): solo si esta
        // pagina tiene al menos un campo.
        if ($n_campos !== null && (int) $n_campos >= 1) {
            $this->assets_campo_global();
        }
    }

    /**
     * Inyecta el `global.css`/`global.js` del plugin en la ficha (spec 012,
     * T019, D6/FR-006/FR-027). Devuelve false si no hay global o no se puede
     * leer; NUNCA es un error fatal: la ficha funciona igual sin estilos.
     *
     * - El CSS va como `<style>` con cada selector prefijado por
     *   `[data-pmu-panel]`, para que el global no pueda romper la tienda.
     * - El JS se engancha como script **antes** de `campo-montar`
     *   (`wp_add_inline_script(..., 'before')`): ese es el UNICO orden que se
     *   le promete al admin (D21). No hay `traducir()` ni tabla de traduccion.
     */
    private function assets_campo_global()
    {
        try {
            $global = $this->pmu_uploads()->leer_global();
        } catch (\Throwable $e) {
            return false;
        }
        $css = $this->css_global_prefijo(isset($global['css']) ? $global['css'] : '');
        $js = isset($global['js']) ? (string) $global['js'] : '';
        if (trim($css) !== '') {
            // Estilo "virtual": handle sin src, solo con el CSS inline.
            wp_register_style('personalizador-pdf-panel-global', false, [], PERSONALIZADOR_PDF_VERSION);
            wp_enqueue_style('personalizador-pdf-panel-global');
            wp_add_inline_style('personalizador-pdf-panel-global', $css);
        }
        if (trim($js) !== '') {
            wp_add_inline_script('personalizador-pdf-campo-montar', $js, 'before');
        }
        return true;
    }

    /**
     * Prefija cada selector del CSS global con `[data-pmu-panel]` (spec 012,
     * D6/FR-006) para que solo pueda aplicar DENTRO del panel de campos y no
     * rompa el tema.
     *
     * Reglas: `sel, sel2` -> `[data-pmu-panel] sel, [data-pmu-panel] sel2`;
     * dentro de `@media`/`@supports`/`@layer`/`@container` se recursea igual;
     * los at-rules de sentencia (`@import`, `@charset`) y los de declaracion
     * (`@font-face`, `@keyframes`) pasan tal cual porque NO llevan selectores.
     * `:root` se reemplaza por el prefijo (`:root` es `<html>` y con el
     * prefijo nunca casaria).
     *
     * Publica (y no privado) para poder probar el prefijo en el arnes.
     */
    public function css_global_prefijo($css, $prefijo = '[data-pmu-panel]')
    {
        $css = trim((string) $css);
        if ($css === '') {
            return '';
        }
        $pos = 0;
        $n = strlen($css);
        $preambulo = '';
        $salida = '';
        while ($pos < $n) {
            $llave = strpos($css, '{', $pos);
            if ($llave === false) {
                $preambulo .= substr($css, $pos); // no hay mas reglas
                break;
            }
            $punto = strpos($css, ';', $pos);
            if ($punto !== false && $punto < $llave) {
                // Statement at-rule (@import, @charset): se deja verbatim.
                $preambulo .= substr($css, $pos, $punto - $pos + 1);
                $pos = $punto + 1;
                continue;
            }
            $cabecera = trim(substr($css, $pos, $llave - $pos));
            $fin = $this->css_llave_de_cierre($css, $llave);
            $cuerpo = substr($css, $llave + 1, $fin - $llave - 1);
            if ($cabecera !== '' && $cabecera[0] === '@') {
                // Sin el `@`: con el includedo, `[^\w-]` casaria en el propio
                // arroba y el nombre saldria vacio (y @media no se prefijaria).
                $nombre = strtolower((string) preg_replace('/[^\w-].*$/s', '', ltrim($cabecera, '@')));
                // Sin el `@`: `$nombre` sale sin arroba, asi que la lista tampoco lo lleva.
                $anidados = ['media', 'supports', 'layer', 'container', 'document'];
                $salida .= $cabecera . '{'
                    . (in_array($nombre, $anidados, true)
                        ? $this->css_global_prefijo($cuerpo, $prefijo)
                        : $cuerpo)
                    . '}';
            } elseif ($cabecera !== '') {
                $salida .= $this->css_prefija_selectores($cabecera, $prefijo) . '{' . $cuerpo . '}';
            }
            $pos = $fin + 1;
        }
        return $preambulo . $salida;
    }

    /** Indice de la llave `}` que cierra la `{` de la posicion dada. */
    private function css_llave_de_cierre($css, $apertura)
    {
        $n = strlen($css);
        $nivel = 0;
        for ($i = $apertura; $i < $n; $i++) {
            $c = $css[$i];
            if ($c === '{') {
                $nivel++;
            } elseif ($c === '}') {
                $nivel--;
                if ($nivel === 0) {
                    return $i;
                }
            }
        }
        return $n - 1; // CSS sin cerrar: se toma el resto como cuerpo
    }

    /**
     * Parte una lista de selectores por las comas de NIVEL 0. Una coma dentro
     * de `:is()`/`:where()`/`:not()` NO separa selectores: si se partiera ahi,
     * `.a:is(.b,.c)` salia `[data-pmu-panel] .a:is(.b,[data-pmu-panel] .c)`,
     * que cambia el significado de la regla (probado).
     */
    private function css_partir_selectores($lista)
    {
        $partes = [];
        $buf = '';
        $niv = 0;
        $len = strlen((string) $lista);
        for ($i = 0; $i < $len; $i++) {
            $c = $lista[$i];
            if ($c === '(') {
                $niv++;
            } elseif ($c === ')') {
                $niv = max(0, $niv - 1);
            }
            if ($c === ',' && $niv === 0) {
                $partes[] = $buf;
                $buf = '';
                continue;
            }
            $buf .= $c;
        }
        $partes[] = $buf;
        return $partes;
    }

    /** Prefija una lista de selectores separados por coma. */
    private function css_prefija_selectores($lista, $prefijo)
    {
        $out = [];
        foreach ($this->css_partir_selectores($lista) as $sel) {
            $sel = trim($sel);
            if ($sel === '') {
                continue;
            }
            $out[] = ($sel === ':root' || $sel === 'html') ? $prefijo : $prefijo . ' ' . $sel;
        }
        return implode(',', $out);
    }

    /**
     * Lee los slugs de PDFs vinculados a un producto Woo (canonico: postmeta
     * lista `_pmu_pdf_slugs`; spec 005 T001). Migracion tolerante: si la lista
     * no existe, se lee el singular `_pmu_pdf_slug` como respaldo de 1 (se
     * conserva, no se migra a la fuerza). Un elemento que no sanea se descarta
     * solo a el (nunca invalida la lista completa). Devuelve string[] saneados
     * y unicos. Requiere WP real: en tests sin Woo devuelve [] (sin espejo).
     */
    public function producto_pdf_slugs($product_id)
    {
        $product_id = (int)$product_id;
        if ($product_id < 1 || !function_exists('get_post_meta')) {
            return [];
        }
        $lista = get_post_meta($product_id, '_pmu_pdf_slugs', true);
        if (is_array($lista) && $lista) {
            $out = [];
            foreach ($lista as $s) {
                try {
                    $out[] = $this->pmu_uploads()->nombre_seguro((string)$s, 'vinculo');
                } catch (\Throwable $e) {
                    continue; // elemento invalido: se descarta solo ese
                }
            }
            return array_values(array_unique($out));
        }
        $uno = trim((string)get_post_meta($product_id, '_pmu_pdf_slug', true));
        if ($uno === '') {
            return [];
        }
        try {
            return [$this->pmu_uploads()->nombre_seguro($uno, 'vinculo')];
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Lee el slug del PDF vinculado a un producto Woo (canonico: postmeta).
     * Compat: primer elemento de producto_pdf_slugs() (spec 005 T001).
     * Requiere WP real: en tests sin Woo devuelve '' (espejo no disponible).
     */
    public function producto_pdf_slug($product_id)
    {
        $todos = $this->producto_pdf_slugs($product_id);
        return $todos ? $todos[0] : '';
    }

    /**
     * Vincula un producto Woo a un PDF: postmeta _pmu_pdf_slugs (lista, canonico;
     * spec 005 T001: agrega sin duplicar; el singular queda como respaldo) +
     * espejo config.json:productos[] (solo lectura informativa).
     */
    public function producto_pdf_vincular($product_id, $pdf)
    {
        $product_id = (int)$product_id;
        if ($product_id < 1 || !function_exists('update_post_meta') || !function_exists('get_post_meta')) {
            throw new \RuntimeException('motor:vinculo:sin_woo');
        }
        $motor = $this->pmu_uploads();
        $nombre = $motor->nombre_seguro($pdf, 'vinculo');
        if (!is_file($motor->ruta_pdf($nombre))) {
            throw new \RuntimeException('motor:vinculo:pdf:inexistente');
        }
        $actual = $this->producto_pdf_slugs($product_id);
        if (!in_array($nombre, $actual, true)) {
            $actual[] = $nombre;
        }
        update_post_meta($product_id, '_pmu_pdf_slugs', $actual);
        $config = $motor->leer_config($nombre);
        $productos = isset($config['productos']) ? (array)$config['productos'] : [];
        $productos[] = $product_id;
        $motor->guardar_config($nombre, ['productos' => $productos]);
        return $nombre;
    }

    /** Desvincula un producto Woo de un PDF (lista postmeta + espejo). */
    public function producto_pdf_desvincular($product_id, $pdf)
    {
        $product_id = (int)$product_id;
        if ($product_id < 1 || !function_exists('delete_post_meta') || !function_exists('update_post_meta')) {
            throw new \RuntimeException('motor:vinculo:sin_woo');
        }
        $motor = $this->pmu_uploads();
        $nombre = $motor->nombre_seguro($pdf, 'vinculo');
        $restantes = [];
        foreach ($this->producto_pdf_slugs($product_id) as $s) {
            if ($s !== $nombre) {
                $restantes[] = $s;
            }
        }
        update_post_meta($product_id, '_pmu_pdf_slugs', $restantes);
        delete_post_meta($product_id, '_pmu_pdf_slug');
        $config = $motor->leer_config($nombre);
        $productos = [];
        foreach ((array)($config['productos'] ?? []) as $pid) {
            if ((int)$pid !== $product_id) {
                $productos[] = (int)$pid;
            }
        }
        $motor->guardar_config($nombre, ['productos' => $productos]);
    }

    /**
     * Sincroniza el vinculo CANONICO (postmeta `_pmu_pdf_slugs` de cada producto)
     * con lo que indico el admin en la consola. La ficha resuelve por ese postmeta,
     * no por el espejo `config.json:productos[]` (constitution I); la consola antes
     * solo escribia el espejo, por lo que el panel nunca aparecia (bug "no veo los
     * campos"). Reutiliza `producto_pdf_vincular/desvincular` (regla de oro: sin
     * duplicados) y es idempotente.
     *
     * Vincula SIEMPRE los productos actuales (no solo los nuevos): repara el
     * postmeta aunque el espejo ya los tuviera, que es justo el caso de los PDFs
     * asociados antes de este arreglo. Desvincula unicamente los que ya no estan.
     */
    private function sincronizar_vinculo_canonico($nombre, array $actuales, array $previos)
    {
        $motor = $this->pmu_uploads();
        $nombre = $motor->nombre_seguro($nombre, 'vinculo');
        $actuales = array_values(array_unique(array_map('intval', $actuales)));
        foreach ($actuales as $pid) {
            if ($pid > 0) {
                $this->producto_pdf_vincular($pid, $nombre);
            }
        }
        foreach ($previos as $pid) {
            $pid = (int)$pid;
            if ($pid > 0 && !in_array($pid, $actuales, true)) {
                $this->producto_pdf_desvincular($pid, $nombre);
            }
        }
    }

    /* ==================== Comprador: vista previa y carrito (spec 004, T013/T015) ==================== */

    /** Draft vigente detectado por carrito_validar() (sid + item_key). */
    private $item_draft_valido = [];

    /** Spec 017 (D1): cache de si el tema Muy Únicos esta activo (null = sin evaluar). */
    private $tema_muyunicos_cache = null;

    /** Tupla de campo por id desde el catalogo (null si no existe). */
    public function campo_por_id($id)
    {
        list($campos, ) = $this->campos_activos();
        $id = (int)$id;
        return isset($campos[$id]) ? $campos[$id] : null;
    }

    /**
     * Sanitiza los valores del panel (POST `valores` = {campo_id: {valor, cliente}}).
     * `cliente` queda como texto plano (etiqueta) y `valor` crudo con longitud
     * acotada; solo acepta ids presentes en el panel (campos elegidos).
     */
    public function valores_sanitizados($crudos, array $camposPanel)
    {
        $limpios = [];
        foreach ((array)$crudos as $cid => $par) {
            $cid = (int)$cid;
            if ($cid < 1 || !isset($camposPanel[$cid]) || !is_array($par)) {
                continue;
            }
            $valor = $par['valor'] ?? '';
            if (is_array($valor)) {
                // Campos con cargador (spec 012) publican valor = [ids de subida].
                // Guardar (string) de un array daba literalmente "Array" y rompia
                // la re-edicion (idsDe("Array") no resuelve ninguna foto). Se
                // preserva la lista, con cada id saneado y acotado; el manifest
                // la guarda como array y el cliente la re-lee con idsDe().
                $ids = [];
                foreach ($valor as $idUno) {
                    $idLimpio = substr(sanitize_text_field((string)$idUno), 0, 200);
                    // El id lo genera el servidor (uuid4 corto, hex de 12).
                    // Un literal legado ("Array") o basura se descarta aca y
                    // nunca vuelve a entrar al manifest.
                    if (preg_match('/^[0-9a-f]{12}$/i', $idLimpio)) {
                        $ids[] = $idLimpio;
                    }
                }
                $valorLimpio = $ids;
            } else {
                $valorLimpio = substr((string)$valor, 0, 2000);
            }
            $limpios[$cid] = [
                'valor' => $valorLimpio,
                'cliente' => sanitize_text_field((string)($par['cliente'] ?? '')),
            ];
        }
        return $limpios;
    }

    /**
     * Datos de render por PDF para la ficha (spec 004, T013/T014): grupos
     * fusionados con plantillas [campoN] (value/preset/settings/repetir),
     * fotos del admin para capas img y mockups vigentes. Nunca lanza.
     */
    public function datos_pdf_render($nombre)
    {
        $vacio = ['pdf' => '', 'pdfUrl' => '', 'grupos' => [], 'fotos' => [], 'mockups' => [], 'preview_omisible' => false,
            'imagenes' => [], 'envolturas' => ['disponible' => false, 'formas' => [], 'defecto' => [], 'usos' => [], 'excepciones' => []]];
        try {
            $nombre = $this->pmu_uploads()->nombre_seguro($nombre, 'ficha_render');
            $vista = $this->vista_grupos($nombre);
            if (!$vista) {
                return $vacio;
            }
            $config = $this->config_de($nombre);
            $repetir = [];
            foreach ((array)($config['placeholders'] ?? []) as $gid => $m) {
                if (is_array($m) && !empty($m['repetir'])) {
                    $repetir[(string)$gid] = true;
                }
            }
            // Envolturas (PowerClip) v2 (formas deduplicadas): la pagina lleva
            // la forma POR DEFECTO de cada grupo (1 por grupo: con eso el
            // mockup dibuja cualquier instancia default SIN pedir nada) + las
            // excepciones (que instancia usa otra forma) + la geometria de las
            // excepciones USADAS en los mockups guardados (la ficha compone sin
            // endpoint publico). El resto se pide bajo demanda.
            $envsInfo = isset($vista['envolturas']) ? (array)$vista['envolturas'] : [];
            $usadas = $this->envolturas_usadas((array)($config['mockups'] ?? []));
            $grupos = [];
            foreach ((array)($vista['grupos'] ?? []) as $g) {
                $gid = (string)$g['id'];
                $info = isset($g['envoltura']) && is_array($g['envoltura']) ? $g['envoltura'] : [];
                $defecto = isset($info['defecto']) ? (int)$info['defecto'] : 0;
                $exc = isset($info['excepciones']) ? (array)$info['excepciones'] : [];
                $envsGrupo = [];
                $defDatos = ['forma' => 0, 'envoltura' => null];
                if (!empty($info['disponible'])) {
                    $defDatos = $this->pmu_uploads()->envoltura_defecto($nombre, $gid);
                    foreach (array_keys((array)($usadas[$gid] ?? [])) as $n) {
                        $k = array_key_exists((string)$n, $exc) ? (int)$exc[(string)$n] : $defecto;
                        if ($k > 0 && $k !== $defecto) {
                            $d = $this->pmu_uploads()->envoltura_datos($nombre, $gid, (int)$n);
                            if (!empty($d['envoltura'])) {
                                $envsGrupo[(string)$n] = $d['envoltura'];
                            }
                        }
                    }
                }
                $grupos[] = [
                    'id' => $gid,
                    'w' => (int)$g['w'],
                    'h' => (int)$g['h'],
                    'cont' => isset($g['cont']) ? (int)$g['cont'] : 1,
                    'tipo' => isset($g['default']) && $g['default'] !== '' ? (string)$g['default'] : 'texto',
                    'value' => isset($g['value']) ? (string)$g['value'] : '',
                    'preset' => isset($g['preset']) ? (string)$g['preset'] : '',
                    'settings' => isset($g['config']) ? (string)$g['config'] : '',
                    'repetir' => !empty($repetir[$gid]),
                    'envs' => $envsGrupo ? $envsGrupo : null,
                    // Envoltura v2: forma por defecto + excepciones + N formas.
                    'env_defecto' => $defDatos['envoltura'],
                    'env_exc' => $exc ? $exc : null,
                    'env_formas' => isset($info['formas']) ? (int)$info['formas'] : 0,
                ];
            }
            return [
                'pdf' => $nombre,
                'pdfUrl' => $this->pmu_uploads()->url_ambito('pdfs')
                    . rawurlencode($nombre) . '/' . rawurlencode($nombre) . '.pdf',
                'grupos' => $grupos,
                'fotos' => $this->mockup_fotos_lista($nombre),
                'mockups' => $this->mockups_con_aplanado($nombre, $config),
                'preview_omisible' => !empty($config['preview_omisible']),
                // Spec 011: catalogo global de imagenes como fuente valida de
                // capas del mockup (capas con `ref = "img:{id}"`). Solo lectura:
                // el catalogo lo escribe unicamente el modulo TextMuy.
                'imagenes' => $this->mockup_catalogo_imagenes(),
                'envolturas' => $envsInfo,
            ];
        } catch (\Throwable $e) {
            return $vacio;
        }
    }

    /**
     * Refs placeholder con `envoltura: true` en los mockups guardados:
     * `{gid: {n: true}}`. Es lo UNICO que la ficha embebe (solo compone con
     * esas capas) y lo que permite avisar cobertura sin mandar el archivo.
     */
    private function envolturas_usadas(array $mockups)
    {
        $usadas = [];
        foreach ($mockups as $m) {
            foreach ((array)(isset($m['capas']) && is_array($m['capas']) ? $m['capas'] : []) as $c) {
                if (!is_array($c) || ($c['tipo'] ?? '') !== 'placeholder' || empty($c['envoltura'])) {
                    continue;
                }
                $partes = explode('#', (string)($c['ref'] ?? ''));
                $gid = strtoupper(trim($partes[0]));
                if (!$this->id_valido($gid)) {
                    continue;
                }
                $n = isset($partes[1]) ? (int)$partes[1] : 1;
                if ($n < 1) {
                    $n = 1;
                }
                if (!isset($usadas[$gid])) {
                    $usadas[$gid] = [];
                }
                $usadas[$gid][(string)$n] = true;
            }
        }
        return $usadas;
    }

    /**
     * Inventario del catalogo `mockups` (exclusivo del editor de mockups,
     * spec 011 T032) para el editor y la ficha.
     * Devuelve `[{id, file, title, cats, url}]` con fisicos verificados
     * (cero 404) y **nunca lanza**: un catalogo ilegible deja la lista vacia y
     * el resto de la consola sigue operativa.
     */
    private function mockup_catalogo_imagenes()
    {
        try {
            $items = $this->pmu_uploads()->listar('mockups')['items'] ?? [];
        } catch (\Throwable $e) {
            return [];
        }
        $salida = [];
        foreach ((array)$items as $it) {
            if (!is_array($it) || empty($it['id']) || empty($it['file']) || empty($it['url'])) {
                continue;
            }
            $salida[] = [
                'id' => (int)$it['id'],
                'file' => (string)$it['file'],
                'title' => (string)($it['title'] ?? ''),
                'cats' => (string)($it['cats'] ?? ''),
                'url' => (string)$it['url'],
            ];
        }
        return $salida;
    }

    /**
     * T013: crea el draft de sesion con los valores del panel y devuelve
     * {sid, item_key, pdfs, mockups[]} al navegador. Anonimo permitido (cookie
     * pmu_sid); el nonce frena CSRF y la capacidad se evalua explicitamente.
     */
    /**
     * Autoriza un request del COMPRADOR (spec 014, FR-001).
     *
     * NO exige `current_user_can('read')`: con checkout sin cuenta —el default
     * de WooCommerce— el invitado tiene que poder armar el pedido entero. Ese
     * `read` era el motivo por el que el flujo completo (vista previa, pool y
     * fotos) no le funcionaba a nadie sin cuenta.
     *
     * La identidad es la COOKIE `pmu_sid` (httponly, SameSite=Lax, 30 dias; la
     * emite `PMU_Sesion::sid_actual()`), **nunca** el `sid` que manda el
     * navegador: aceptar el del POST dejaria escribir y leer en la sesion de otro
     * comprador con solo el nonce (que es publico: va impreso en la ficha). Por
     * eso el `sid` del POST se ignora y se usa siempre el de la cookie.
     *
     * Con `item_key` no vacio el item tiene que existir bajo ESE sid: si no,
     * un `item_key` inventado crearia carpetas nuevas.
     *
     * @return string El sid verificado (el de la cookie).
     */
    private function sesion_del_comprador()
    {
        $sesion = $this->sesion();
        $sid = $sesion->sid_actual();
        $item = isset($_POST['item_key'])
            ? sanitize_text_field(wp_unslash((string)$_POST['item_key'])) : '';
        if ($item !== '' && !is_array($sesion->leer_manifest($sid, $item))) {
            wp_send_json_error('motor:sesion:item:ajeno');
        }
        return $sid;
    }

    public function handle_vista_previa()
    {
        $nonce = (string)($_REQUEST['_wpnonce'] ?? '');
        if (!wp_verify_nonce($nonce, 'personalizador_pdf_vista_previa')) {
            wp_send_json_error('motor:nonce:invalido');
        }
        // El nonce va primero: no se toca la sesion de un request sin nonce valido.
        $sid = $this->sesion_del_comprador();
        // Spec 005 (FR-1.3): la ficha resuelve la LISTA de PDFs del producto y el
        // navegador declara los elegibles; el servidor los sanea (T003) sin
        // evaluar la validez (Const. III).
        $producto = isset($_POST['producto']) ? (int)$_POST['producto'] : 0;
        $pdf = isset($_POST['pdf']) ? sanitize_file_name(wp_unslash((string)$_POST['pdf'])) : '';
        $declarados = null;
        $descartados = [];
        if ($producto > 0) {
            $panel = $this->panel_producto($producto);
            if (!$panel) {
                wp_send_json_error('motor:panel:no_disponible');
            }
            $declarados = $this->pdfs_declarados();
            $descartados = [];
            if ($declarados === null) {
                // Sin declaración (cliente antiguo o shortcode): comportamiento 004.
                $pdfs = [];
                foreach ($panel['pdfs'] as $asoc) {
                    $pdfs[] = (string)$asoc['pdf'];
                }
            } else {
                // Con declaración—even vacía— el servidor decide el snapshot.
                $snapshot = $this->sanear_pdfs_declarados($producto, $declarados);
                $pdfs = $snapshot['pdfs'];
                $descartados = $snapshot['descartados'];
                if (!$pdfs) {
                    wp_send_json_error('motor:sesion:snapshot:vacio');
                }
            }
            $camposPanel = $panel['campos'];
        } else {
            $panel = $this->panel_ficha($pdf);
            if (!$panel) {
                wp_send_json_error('motor:panel:no_disponible');
            }
            $pdfs = [$panel['pdf']];
            $camposPanel = $panel['campos'];
        }
        $crudos = isset($_POST['valores']) ? $_POST['valores'] : [];
        if (is_string($crudos)) {
            $crudos = json_decode(wp_unslash($crudos), true);
        }
        $valores = $this->valores_sanitizados($crudos, $camposPanel);
        $edicion = false;
        try {
            $sesion = $this->sesion();
            // T016 (re-edicion): con `item_key` vigente se REUSA el item (mismo
            // item_key, mismos PNG del pool) y solo se refrescan los valores; sin
            // el, se crea el borrador habitual.
            $previo = isset($_POST['item_key']) ? sanitize_text_field(wp_unslash((string)$_POST['item_key'])) : '';
            $manifest = $previo !== '' ? $sesion->leer_manifest($sid, $previo) : null;
            $enItem = is_array($manifest) ? array_map('strval', (array)($manifest['pdfs'] ?? [])) : [];
            $panelPdf = [];
            if ($producto > 0) {
                foreach ((array)($panel['pdfs'] ?? []) as $asocPdf) {
                    $panelPdf[] = (string)($asocPdf['pdf'] ?? '');
                }
                $reutilizable = (bool)array_intersect($enItem, $panelPdf);
            } else {
                $pdfUno = $this->pmu_uploads()->nombre_seguro($pdf, 'panel');
                $reutilizable = in_array($pdfUno, $enItem, true);
            }
            if (is_array($manifest) && $enItem && $reutilizable) {
                $item = (string)$manifest['item_key'];
                $manifest['valores'] = $valores ? $valores : new \stdClass();
                // Spec 005 (D7): el snapshot del item se REEMPLAZA (nunca se
                // fusiona con el anterior) por los elegibles de esta edicion.
                $manifest['pdfs'] = array_values($pdfs);
                $manifest['pdfs_descartados'] = array_values($descartados);
                // Re-editar invalida el visto bueno anterior: el estado vuelve a
                // sin_vista hasta que se regenere el pool (o queda omisible).
                $manifest['preview_estado'] = $manifest['preview_estado'] === PMU_Sesion::ESTADO_OMISIBLE
                    ? PMU_Sesion::ESTADO_OMISIBLE : PMU_Sesion::ESTADO_SIN_VISTA;
                $sesion->guardar_manifest($sid, $item, $manifest);
                // El snapshot sustituye al anterior también para el pool: no
                // quedan PNG de un PDF que ya no aplica en este item.
                $sesion->pool_filtrar_pdfs($sid, $item, $pdfs);
                $edicion = true;
            } else {
                $item = $sesion->crear_draft($sid, $pdfs);
                $manifest = $sesion->leer_manifest($sid, $item);
                if (is_array($manifest)) {
                    $manifest['valores'] = $valores ? $valores : new \stdClass();
                    $manifest['pdfs_descartados'] = array_values($descartados);
                    $sesion->guardar_manifest($sid, $item, $manifest);
                }
            }
            // Spec 035: ya no hay `subidas/` que podar. Los originales viven en la
            // carpeta COMPARTIDA de la sesion (otro item puede usar la misma foto) y
            // la composicion se materializa al generar el PDF.
        } catch (\Throwable $e) {
            wp_send_json_error($e->getMessage());
        }
        $render = [];
        foreach ($pdfs as $uno) {
            $render[] = $this->datos_pdf_render($uno);
        }
        wp_send_json_success([
            'sid' => $sid,
            'item_key' => $item,
            'edicion' => $edicion,
            'elegibles' => array_values($pdfs),
            'descartados' => array_values($descartados),
            'pdfs' => $render,
            // Render parcial (T016): hashes ya generados + URL del pool para
            // recomponer los mockups sin volver a subir lo que no cambio.
            'archivos' => is_array($manifest) ? array_values((array)($manifest['archivos'] ?? [])) : [],
            'pool_url' => $this->pmu_uploads()->url_sesion_item($sid, $item),
        ]);
    }

    /**
     * Snapshot del item (spec 005, T009/D7): sanea lo declarado por el navegador
     * (asociado + activo, sin duplicados) y, sin declaracion, usa los PDFs
     * activos del producto (comportamiento 004 intacto). Devuelve
     * ['pdfs' => aceptados, 'descartados' => auditoria].
     */
    private function snapshot_item($product_id, array $panel)
    {
        $declarados = $this->pdfs_declarados();
        if ($declarados !== null) {
            return $this->sanear_pdfs_declarados($product_id, $declarados);
        }
        $pdfs = [];
        foreach ($panel['pdfs'] as $asoc) {
            $pdfs[] = (string)$asoc['pdf'];
        }
        return ['pdfs' => $pdfs, 'descartados' => []];
    }

    /**
     * Sanea los PDFs declarados por el navegador (spec 005 T003): intersecta
     * con la asociacion al producto (`_pmu_pdf_slugs` + espejo) y con
     * `tienda{pid}.activo !== false`; sin duplicados en ninguno de los dos
     * conjuntos (un aceptado NUNCA aparece en descartados; un declarado no
     * saneable se audita crudo y acotado). PHP nunca evalua la expresion
     * `validez` (Const. III): solo pertenencia. Devuelve
     * ['pdfs' => aceptados, 'descartados' => resto] para el snapshot.
     */
    public function sanear_pdfs_declarados($product_id, array $declarados)
    {
        $product_id = (int)$product_id;
        $asociados = $this->producto_pdf_slugs($product_id);
        $pdfs = [];
        $descartados = [];
        $anota = function ($n) use (&$descartados) {
            if (!in_array($n, $descartados, true)) {
                $descartados[] = $n;
            }
        };
        foreach ($declarados as $d) {
            try {
                $nombre = $this->pmu_uploads()->nombre_seguro((string)$d, 'snapshot');
            } catch (\Throwable $e) {
                // Declarado no saneable: se audita crudo (acotado), nunca se acepta.
                $crudo = substr(trim((string)$d), 0, 64);
                if ($crudo !== '') {
                    $anota($crudo);
                }
                continue;
            }
            if (!in_array($nombre, $asociados, true)) {
                $anota($nombre);
                continue;
            }
            if (in_array($nombre, $pdfs, true)) {
                continue; // duplicado de un elegible: ya congelado, no se audita
            }
            $tienda = $this->config_de($nombre);
            $conf = isset($tienda['tienda'][(string)$product_id]) && is_array($tienda['tienda'][(string)$product_id])
                ? $tienda['tienda'][(string)$product_id] : ['activo' => true];
            if (array_key_exists('activo', $conf) && empty($conf['activo'])) {
                $anota($nombre);
                continue;
            }
            $pdfs[] = $nombre;
        }
        return ['pdfs' => $pdfs, 'descartados' => $descartados];
    }

    /**
     * Clave de regeneracion del pool (contrato sesion-item.md):
     * sha1(valor|preset|settings|WxH) y, si hay overrides resueltos,
     * `|{json}` al final (spec 015, T016/FR-005). SIN overrides la cadena es
     * IDENTICA a la del contrato viejo: los pools ya generados siguen validos.
     * El cliente arma la MISMA cadena en `PURO.hashRender` (assets/tienda.js),
     * enviando el JSON fusionado en el campo `overrides`.
     */
    public static function hash_pool($valor, $preset, $settings, $w, $h, $overrides = '')
    {
        $clave = (string)$valor . '|' . (string)$preset . '|' . (string)$settings . '|'
            . (int)$w . 'x' . (int)$h;
        $ov = (string)$overrides;
        if ($ov !== '') {
            $clave .= '|' . $ov;
        }
        return sha1($clave);
    }

    /**
     * T014: recibe los PNG del pool renderizados en el navegador (RenderCore)
     * y los guarda con PMU_Sesion::guardar_png() (pool dedicado del item).
     * Anonimo permitido; nonce de la vista previa. Con `limpiar=1` reemplaza
     * los PNG previos del grupo (regeneracion idempotente, nunca duplicados).
     */
    public function handle_pool_png()
    {
        $nonce = (string)($_REQUEST['_wpnonce'] ?? '');
        if (!wp_verify_nonce($nonce, 'personalizador_pdf_vista_previa')) {
            wp_send_json_error('motor:nonce:invalido');
        }
        try {
            $sesion = $this->sesion();
            $motor = $this->pmu_uploads();
            // Identidad por cookie (invitados incluidos); el `sid` del POST se ignora.
            $sid = $this->sesion_del_comprador();
            $item = sanitize_text_field(wp_unslash((string)($_POST['item_key'] ?? '')));
            $pdf = sanitize_file_name(wp_unslash((string)($_POST['pdf'] ?? '')));
            $grupo = strtoupper(sanitize_text_field(wp_unslash((string)($_POST['grupo'] ?? ''))));
            $manifest = $sesion->leer_manifest($sid, $item);
            if (!is_array($manifest)
                || ($manifest['item_key'] ?? '') !== $item
                || !in_array($motor->nombre_seguro($pdf, 'pool'), array_map('strval', (array)($manifest['pdfs'] ?? [])), true)) {
                throw new \RuntimeException('motor:sesion:item:ausente');
            }
            $pdf = $motor->nombre_seguro($pdf, 'pool');
            $valido = false;
            foreach ((array)($this->analisis_de($pdf)['grupos'] ?? []) as $g) {
                if (isset($g['id']) && strtoupper((string)$g['id']) === $grupo) {
                    $valido = true;
                    break;
                }
            }
            if (!$valido || !preg_match('/^[0-9A-F]{6}$/', $grupo)) {
                throw new \RuntimeException('motor:pool:grupo:invalido');
            }
            // Spec 035 (D9): las fotos se **declaran** con `{id, receta}` por
            // instancia. El servidor NO recibe bytes: la composicion la materializa
            // `Compositor` al generar el PDF, con nombre determinista por receta (el
            // nombre es el cache y dos instancias iguales comparten archivo).
            if (isset($_POST['fotos'])) {
                $entradas = json_decode((string) wp_unslash($_POST['fotos']), true);
                if (!is_array($entradas)) {
                    throw new \RuntimeException('motor:pool:fotos:invalido');
                }
                wp_send_json_success(['filas' => $sesion->registrar_fotos($sid, $item, $pdf, $grupo, $entradas)]);
            }
            $bytes = '';
            if (isset($_FILES['png']) && is_array($_FILES['png']) && !empty($_FILES['png']['tmp_name'])) {
                if ((int)$_FILES['png']['size'] > 8388608) {
                    throw new \RuntimeException('motor:pool:png:tamano');
                }
                $bytes = (string)@file_get_contents((string)$_FILES['png']['tmp_name']);
            } elseif (isset($_POST['png_data'])) {
                $dataurl = (string)wp_unslash($_POST['png_data']);
                $coma = strpos($dataurl, ',');
                if ($coma !== false) {
                    $bin = base64_decode(substr($dataurl, $coma + 1), true);
                    $bytes = is_string($bin) ? $bin : '';
                }
            }
            // Spec 026 (D2): se valida por la **FIRMA** de los bytes, no por el
            // nombre del fichero. Se aceptan PNG **y** WebP (y GIF/JPEG, que el
            // Motor tambien sabe leer); el formato que se guarde lo decide la
            // conversion del servidor (D3).
            $firma = PMU_Sesion::firma_imagen($bytes);
            if ($firma === null) {
                throw new \RuntimeException('motor:pool:png:invalido');
            }
            if (!empty($_POST['limpiar'])) {
                $sesion->limpiar_grupo($sid, $item, $pdf, $grupo);
            }
            // wp_unslash: el JSON de overrides llega con comillas escapadas
            // (add_magic_quotes, AGENTS XI); sin esto el hash del servidor no
            // coincidiria con el del cliente y el render parcial no reusaria.
            $ov = (string) wp_unslash($_POST['overrides'] ?? '');
            $hash = self::hash_pool(
                (string) wp_unslash($_POST['valor'] ?? ''),
                (string) wp_unslash($_POST['preset'] ?? ''),
                (string) wp_unslash($_POST['settings'] ?? ''),
                (int) ($_POST['w'] ?? 0),
                (int) ($_POST['h'] ?? 0),
                $ov
            );
            // Spec 029 (D3): `indice` = POSICION de la instancia (el Motor la usa
            // como orden); sin el se conserva el numero de archivo.
            $indice = isset($_POST['indice']) ? (int) $_POST['indice'] : null;
            $fila = $sesion->guardar_imagen($sid, $item, $pdf, $grupo, $bytes, $hash, $indice);
        } catch (\Throwable $e) {
            wp_send_json_error($e->getMessage());
        }
        wp_send_json_success($fila);
    }

    /**
     * Sube una foto del comprador al item de su sesion (spec 012, T022/US6,
     * FR-031, D14/D15). Responde `['id','file','mime','bytes']`: el `id` lo
     * elige el servidor y es lo unico que vuelve al cliente, que nunca compone
     * una ruta.
     *
     * El archivo llega en `$_FILES['imagen']` (un File de un FormData, jamas en
     * `$_POST`) o como dataURL en `imagen_data`. Techo alto por archivo
     * (`motor:subida:tamano`): es defensa, no limite de producto (D15).
     */
    public function handle_subida()
    {
        // Primero la sesion: `sesion()` carga `class-pmu-sesion.php` de forma
        // perezosa, y el tope de tamano vive en esa clase.
        $sesion = $this->sesion();
        $nonce = (string) ($_REQUEST['_wpnonce'] ?? '');
        if (!wp_verify_nonce($nonce, 'personalizador_pdf_vista_previa')) {
            wp_send_json_error('motor:nonce:invalido');
        }
        // Identidad por cookie: un invitado puede subir su foto, pero solo a SU
        // item (el `sid` del POST se ignora y el item se valida contra la cookie).
        $sid = $this->sesion_del_comprador();
        $item = sanitize_text_field(wp_unslash((string) ($_POST['item_key'] ?? '')));
        $bytes = '';
        try {
            if (isset($_FILES['imagen']['tmp_name']) && is_uploaded_file((string) $_FILES['imagen']['tmp_name'])) {
                if ((int) ($_FILES['imagen']['size'] ?? 0) > PMU_Sesion::TOPE_SUBIDA_BYTES) {
                    throw new \RuntimeException('motor:subida:tamano');
                }
                $bytes = (string) @file_get_contents((string) $_FILES['imagen']['tmp_name']);
            } elseif (isset($_POST['imagen_data'])) {
                $dataurl = (string) wp_unslash($_POST['imagen_data']);
                $coma = strpos($dataurl, ',');
                if ($coma === false) {
                    throw new \RuntimeException('motor:subida:formato:invalido');
                }
                $b64 = base64_decode((string) substr($dataurl, $coma + 1), true);
                if ($b64 === false) {
                    throw new \RuntimeException('motor:subida:formato:invalido');
                }
                if (strlen($b64) > PMU_Sesion::TOPE_SUBIDA_BYTES) {
                    throw new \RuntimeException('motor:subida:tamano');
                }
                $bytes = $b64;
            }
            if ($bytes === '') {
                throw new \RuntimeException('motor:subida:falta:imagen');
            }
            $sesion = $this->sesion();
            // D7: la subida ocurre ANTES de la vista previa, asi que el item
            // puede no existir todavia. Si no llega, se crea un borrador para el
            // PDF del panel y se devuelve su item_key: el cliente lo guarda y la
            // vista previa lo REUSA (no abre un segundo item).
            $creado = false;
            if ($item === '') {
                // Spec 037 (C0/T004): el cotizador pide un item SIN PDF. Su contexto
                // viaja en el manifest (`contexto = 'cotizador'`), el item se llama
                // `cot-{8 hex}` y nace con `preview_estado = 'omisible'`.
                $contexto = sanitize_key(wp_unslash((string) ($_POST['contexto'] ?? '')));
                $pdf = sanitize_file_name(wp_unslash((string) ($_POST['pdf'] ?? '')));
                // Spec 037 Enmienda v2: en el COTIZADOR, `pdf` es la PLANTILLA importada de
                // esa categoria+tamano (slug sin `.pdf`). En la ficha sigue siendo el
                // nombre del PDF del panel (comportamiento de siempre): no se toca.
                $pdfs = [];
                if ($contexto === 'cotizador') {
                    if ($pdf !== '') {
                        $slug = preg_replace('/\.pdf$/i', '', $pdf);
                        $slug = $this->pmu_uploads()->nombre_seguro((string) $slug, 'subida');
                        // `dir_pdf()` LANZA si no existe: se comprueba con try/catch.
                        $existePlantilla = false;
                        try {
                            $existePlantilla = is_dir($this->pmu_uploads()->dir_pdf($slug));
                        } catch (\Throwable $e) {
                            $existePlantilla = false;
                        }
                        if ($existePlantilla) {
                            $pdfs = [$slug];
                        }
                    }
                } elseif ($pdf !== '') {
                    $pdfs = [$this->pmu_uploads()->nombre_seguro($pdf, 'subida')];
                }
                $item = $sesion->crear_draft($sid, $pdfs, $contexto);
                $creado = true;
            }
            // Spec 039 (D5): la subida NO calcula familia (eso era el modelo "familias",
            // ya retirado). El `id` = sha12 del contenido lo deriva `guardar_subida()`, asi
            // que re-subir la misma foto reusa la fila (dedupe por `id`, C7 de la 035).
            // Spec 035 (D9): los `params` de la RECETA v2 viajan CON la subida y el
            // servidor los estampa en la fila: son lo unico con lo que `Compositor`
            // puede componer la foto al generar el PDF (el hash es irreversible).
            $paramsSubida = json_decode((string)wp_unslash($_POST['params'] ?? ''), true);
            if (!is_array($paramsSubida)) { $paramsSubida = []; }
            $fila = $sesion->guardar_subida($sid, $item, $bytes, '', $paramsSubida);
            $fila['sid'] = $sid;
            $fila['item_key'] = $item;
            $fila['item_nuevo'] = $creado;
            // Spec 037 Enmienda v3 (FR-043): con PLANTILLA, el arte del comprador se
            // declara contra el GRUPO del PDF importado. Sin esto el item nace con
            // `pdfs` pero sin `manifest.archivos[]` y el imprimible del pedido no se
            // puede generar ("Sin imagenes para procesar el pedido").
            $contextoSubida = isset($contexto) ? (string)$contexto : '';
            if ($contextoSubida === '') {
                $manSubida = $sesion->leer_manifest($sid, $item);
                $contextoSubida = is_array($manSubida) ? (string)($manSubida['contexto'] ?? '') : '';
            }
            if ($contextoSubida === PMU_Cotizador::CONTEXTO) {
                $this->enlazar_diseno_cotizador($sid, $item, isset($pdfs) ? $pdfs : [], (string)($fila['id'] ?? ''), sanitize_text_field(wp_unslash((string)($_POST['grupo'] ?? ''))));
            }
            // Spec 030 (D14/D23): la URL viaja CON el dato (endpoint protegido).
            $fila['url'] = $this->url_biblioteca_imagen($item, (string)($fila['id'] ?? ''));
        } catch (\Throwable $e) {
            wp_send_json_error($e->getMessage());
        }
        wp_send_json_success($fila);
    }

    /**
     * Enmienda v3 (FR-043): enlaza el arte del cotizador con el grupo de su plantilla.
     *
     * Best-effort: un fallo NO frena la subida ni la venta (D9); queda en el log del
     * pedido con la causa `cotizador:*`.
     */
    private function enlazar_diseno_cotizador($sid, $item, array $pdfs, $diseno_id, $grupo = 'todos')
    {
        if ($diseno_id === '') {
            return;
        }
        $sesion = $this->sesion();
        if (!$pdfs) {
            $man = $sesion->leer_manifest($sid, $item);
            $pdfs = is_array($man) ? array_map('strval', (array)($man['pdfs'] ?? [])) : [];
        }
        if (!$pdfs) {
            return;
        }
        $cot = $this->cotizador();
        if (!$cot->activo()) {
            return;
        }
        foreach ($pdfs as $slug) {
            try {
                if ($cot->enlazar_diseno($sid, $item, (string)$slug, $diseno_id, $grupo) !== '') {
                    return; // un grupo por item: la primera plantilla con grupos manda
                }
            } catch (\Throwable $e) {
                $this->log_pedido('cotizador:enlazar ' . $slug . ' err=' . $e->getMessage());
            }
        }
    }

    /**
     * Resuelve un id de subida a su URL publica (spec 012, T027, FR-036).
     *
     * El id NUNCA se usa para armar una ruta: se busca en `manifest.subidas[]`
     * y, si no esta, se responde `ok:false` (el cliente omite esa instancia, no
     * inventa nada). Es la foto original del comprador tal como la subio
     * (el recorte al tamano del hueco lo hace el navegador).
     */
    public function handle_subida_url()
    {
        $nonce = (string) ($_REQUEST['_wpnonce'] ?? '');
        if (!wp_verify_nonce($nonce, 'personalizador_pdf_vista_previa')) {
            wp_send_json_error('motor:nonce:invalido');
        }
        // Identidad por cookie: el `sid` del POST se ignora (spec 014).
        $sid = $this->sesion_del_comprador();
        $item = sanitize_text_field(wp_unslash((string) ($_POST['item_key'] ?? '')));
        $id = sanitize_text_field(wp_unslash((string) ($_POST['id'] ?? '')));
        try {
            $sesion = $this->sesion();
            $rutas = $sesion->resolver_subidas($sid, $item, [$id]);
            $ruta = !empty($rutas) ? (string)reset($rutas) : '';
            if ($ruta === '' || !is_file($ruta)) {
                // Spec 042: original de la identidad (todavia sin fila en el item).
                $identidad = $this->biblioteca_identidad();
                $uid = (int)($identidad['uid'] ?? 0);
                $ruta = (string)$sesion->resolver_original($id, (string)$uid, $sid);
                if ($ruta !== '' && is_file($ruta)) {
                    $hash = $this->media()->identidad($uid, $sid);
                    wp_send_json_success(['id' => $id, 'url' => $this->media()->url_imagen($id, $hash)]);
                }
                wp_send_json_error('motor:subida:id:ausente');
            }
        } catch (\Throwable $e) {
            wp_send_json_error($e->getMessage());
        }
        wp_send_json_success(['id' => $id, 'url' => $this->url_escudo_media($ruta)]);
    }

    /**
     * Identidad del comprador para la biblioteca (spec 030, D2/D3/R1).
     *
     * Invitado: la cookie `pmu_sid` (spec 014). Registrado: la cuenta mas la
     * lista de sesiones ligadas (`_pmu_sids`), que escribe el hook
     * `woocommerce_guest_session_to_user_id` (o el fallback `wp_login`).
     * Devuelve ['clave' => string, 'uid' => int, 'sids' => string[]].
     */
    /**
     * Spec 030 (T035/D3): vincula el `sid` del invitado a su cuenta al loguearse, para
     * que su historial (sesiones y pedidos) lo siga en cualquier dispositivo. Se
     * registra en `wp_login` y en el hook de Woo 8.8+ (`woocommerce_guest_session_to_user_id`,
     * que puede llegar como filtro con el id o como accion con el id de sesion). El `sid`
     * sale de la COOKIE vigente (D3): el servidor no lo acepta del POST.
     */
    public function vinculo_sid_usuario($arg1 = 0, $arg2 = '')
    {
        $uid = (int)$arg1;
        if ($uid < 1 && is_object($arg2) && isset($arg2->ID)) {
            $uid = (int)$arg2->ID;
        }
        if ($uid < 1 && function_exists('get_current_user_id')) {
            $uid = (int)get_current_user_id();
        }
        if ($uid < 1 || !function_exists('get_user_meta') || !function_exists('update_user_meta')) {
            return;
        }
        $sid = (string)$this->sesion()->sid_actual();
        if ($sid === '') {
            return;
        }
        // Spec 040 (T031): FUSIONADO con el vinculo: al iniciar sesion (o al crearse la
        // cuenta en el checkout) los originales de la sesion anonima pasan a la carpeta
        // del cliente. Idempotente y best-effort: nunca tumba el login.
        try {
            $this->sesion()->migrar_uploads_a_cliente($sid, $uid);
        } catch (\Throwable $e) {
            // La migracion se reintenta en el proximo login.
        }
        $lista = [];
        foreach ((array)get_user_meta($uid, '_pmu_sids', true) as $s) {
            $s = (string)$s;
            if ($s !== '' && !in_array($s, $lista, true)) {
                $lista[] = $s;
            }
        }
        if (in_array($sid, $lista, true)) {
            return;
        }
        $lista[] = $sid;
        if (count($lista) > 20) {
            $lista = array_slice($lista, -20);
        }
        update_user_meta($uid, '_pmu_sids', $lista);
    }

    /** Mismo vinculo, como FILTRO de Woo 8.8+: anota y devuelve el id sin tocar nada. */
    public function vinculo_sid_filtro($cliente_id)
    {
        $this->vinculo_sid_usuario((int)$cliente_id);
        return $cliente_id;
    }

    /**
     * Spec 030 (§6 P2/P4): MEDICION (solo lectura) de la biblioteca por IDENTIDAD. Recorre
     * los manifiestos de `tmp/sesion-{sid}/{item}/` y `orders/{oid}/{item}/`, agrupa las filas
     * `subidas` por `sid` y devuelve un resumen para el smoke. No escribe nada y no decide
     * nada: la cuota (D20) y el "ver mas" (P4) se deciden con estos numeros.
     */
    private function biblioteca_peso_identidades()
    {
        $motor = $this->pmu_uploads();
        $porSid = [];
        $items = 0;
        $fotos = 0;
        $bytes = 0;
        foreach (['tmp', 'orders'] as $ambito) {
            $raiz = $motor->dir_ambito($ambito);
            if (!is_dir($raiz)) {
                continue;
            }
            // Spec 035 (D5): `orders` suma un nivel (el cliente). `tmp` conserva
            // los 2 de siempre (`sesion-{sid}/{item}`).
            $esOrders = ($ambito === 'orders');
            foreach ((array)glob($raiz . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) as $nivel1) {
                $nivel2s = $esOrders
                    ? (array)glob($nivel1 . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR)
                    : [$nivel1];
                foreach ($nivel2s as $nivel2) {
                    // `orders/{clave}/uploads/` no es un pedido: `ctype_digit` lo
                    // deja fuera sin nombrarlo.
                    if ($esOrders && !ctype_digit(basename($nivel2))) {
                        continue;
                    }
                    foreach ((array)glob($nivel2 . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) as $dirItem) {
                        $man = json_decode((string)@file_get_contents($dirItem . DIRECTORY_SEPARATOR . 'manifest.json'), true);
                        if (!is_array($man) || empty($man['subidas'])) {
                            continue;
                        }
                        $items++;
                        $sid = (string)($man['sid'] ?? '');
                        if (!isset($porSid[$sid])) {
                            $porSid[$sid] = ['fotos' => 0, 'bytes' => 0, 'contenedores' => 0];
                        }
                        $porSid[$sid]['contenedores']++;
                        foreach ((array)$man['subidas'] as $fila) {
                            if (!is_array($fila)) {
                                continue;
                            }
                            $fotos++;
                            $porSid[$sid]['fotos']++;
                            $n = (int)($fila['bytes'] ?? 0);
                            if ($n < 1 && !empty($fila['file'])) {
                                $n = (int)@filesize($dirItem . DIRECTORY_SEPARATOR
                                    . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, (string)$fila['file']));
                            }
                            $bytes += $n;
                            $porSid[$sid]['bytes'] += $n;
                        }
                    }
                }
            }
        }
        $max = 0;
        foreach ($porSid as $dato) {
            $max = max($max, (int)$dato['contenedores']);
        }
        return ['resumen' => count($porSid) . ' identidad(es) · ' . $fotos . ' fotos · '
            . number_format($bytes / 1024, 0, ',', '.') . ' KB · max ' . $max . ' contenedores ('
            . $items . ' items con fotos)'
            . ($max > 10 ? ' — revisar P4 (el tope de 10 contenedores ya corta fotos)' : '')];
    }

    private function biblioteca_identidad()
    {
        $sesion = $this->sesion();
        $sid = $sesion->sid_actual();
        $uid = function_exists('get_current_user_id') ? (int)get_current_user_id() : 0;
        $sids = $sid !== '' ? [$sid] : [];
        if ($uid > 0 && function_exists('get_user_meta')) {
            foreach ((array)get_user_meta($uid, '_pmu_sids', true) as $s) {
                $s = (string)$s;
                if ($s !== '' && !in_array($s, $sids, true) && count($sids) < 20) {
                    $sids[] = $s;
                }
            }
        }
        return [
            'clave' => $uid > 0 ? ('u' . $uid) : ('s' . substr($sid, 0, 8)),
            'uid' => $uid,
            'sids' => $sids,
        ];
    }

    /* (spec 040 T024: `biblioteca_version()` RETIRADO. La revision del listado ahora se
     *  calcula sobre el catalogo: mtime + ids; no hay contenedores que sellar.) */


    /**
     * Spec 039 (D5): se retiraron `biblioteca_familias()`, `biblioteca_familia_de()`,
     * `biblioteca_ruta_familia()` y `url_biblioteca_imagen_madre()`: el modelo "familias"
     * murio. La identidad es el `id` (sha12) y la galeria lista **imagenes**
     * (`PMU_Sesion::imagenes()`), no familias. La URL se arma por `id`
     * (`url_biblioteca_imagen_id()`); borrar lo hace `borrar_original_item()`.
     */
    /**
     * Spec 039 (D5): URL protegida de una imagen por su `id` (identidad = sha12).
     *
     * Es la variante del `listar`, donde la fila ya no trae `madre`/`item_key`:
     * la galeria pide la imagen por `id` y el servidor la resuelve con el escaneo
     * del comprador (`biblioteca_servir_imagen`). Misma politica de acceso (D14).
     */
    private function url_biblioteca_imagen_id($id, $op = 'imagen')
    {
        $id = (string)$id;
        if ($id === '') {
            return '';
        }
        return add_query_arg([
            'action' => 'personalizador_pdf_biblioteca',
            'op' => ($op === 'miniatura') ? 'miniatura' : 'imagen',
            'id' => $id,
            '_wpnonce' => wp_create_nonce('personalizador_pdf_vista_previa'),
        ], admin_url('admin-post.php'));
    }

    /**
     * URL protegida de una imagen (spec 030, D14/D23): endpoint unico con
     * `op=imagen`, identidad por cookie y nonce. La miniatura y la vista grande
     * usan la MISMA URL, asi que el navegador la sirve de su cache.
     */
    private function url_biblioteca_imagen($item_key, $id)
    {
        $item_key = (string)$item_key;
        $id = (string)$id;
        if ($item_key === '' || $id === '') {
            return '';
        }
        return add_query_arg([
            'action' => 'personalizador_pdf_biblioteca',
            'op' => 'imagen',
            'item_key' => $item_key,
            'id' => $id,
            '_wpnonce' => wp_create_nonce('personalizador_pdf_vista_previa'),
        ], admin_url('admin-post.php'));
    }

    /**
     * Endpoint unico de la biblioteca (spec 030, D19): `op=` con nonce e
     * identidad por cookie (spec 014). `imagen` es la UNICA via de lectura de una
     * foto (no hay URLs crudas de `uploads/`).
     */
    public function handle_biblioteca()
    {
        $nonce = (string)($_REQUEST['_wpnonce'] ?? '');
        if (!wp_verify_nonce($nonce, 'personalizador_pdf_vista_previa')) {
            wp_send_json_error('motor:nonce:invalido');
        }
        $op = sanitize_key(wp_unslash((string)($_REQUEST['op'] ?? '')));
        // Spec 042: el respaldo tambien asegura config/cookie para la proxima
        // apertura liviana. No cambia la autorizacion (nonce + capability).
        $media = $this->media();
        $media->config_crear();
        $media->cookie_uid_emitir();
        try {
            $sid = $this->sesion_del_comprador();
            if ($op === 'imagen') {
                $this->biblioteca_servir_imagen($sid);
                return;
            }
            if ($op === 'miniatura') {
                // Spec 040 (A2): la tira pide MINIATURAS (128 px), no la foto completa.
                $this->biblioteca_servir_miniatura($sid);
                return;
            }
            if ($op === 'listar') {
                // Spec 042: el respaldo comparte el lector puro (mismos ids/orden)
                // y agrega identidad, revision y miniaturas embebidas.
                $identidad = $this->biblioteca_identidad();
                $identidad['sid'] = $sid;
                $uploads = $this->pmu_uploads();
                $dir = $uploads->dir_uploads_identidad($identidad);
                if (!is_array($uploads->catalogo_leer($dir))) {
                    // Spec 040 (F-006): carpeta sin catalogo: se reconstruye una vez.
                    $uploads->catalogo_reconstruir($dir);
                }
                $hash = $media->identidad((int)($identidad['uid'] ?? 0), $sid);
                $desde = sanitize_text_field(wp_unslash((string)($_REQUEST['desde'] ?? '')));
                $res = PMU_Lectura::listar($dir, [
                    'desde' => $desde,
                    'identidad' => $hash,
                    'url' => function ($id, $op2) {
                        return $this->url_biblioteca_imagen_id($id, $op2);
                    },
                    'thumb_data' => true,
                ]);
                if (isset($res['error'])) {
                    // Sin catalogo utilizable: lista vacia (no romper la galeria).
                    wp_send_json_success([
                        'revision' => '',
                        'sin_cambios' => false,
                        'identidad' => $hash,
                        'fotos' => [],
                        'totales' => ['fotos' => 0, 'bytes' => 0],
                    ]);
                }
                wp_send_json_success($res);
            }
            // Spec 039 (D5/D6): `op=usos` y `op=usar` se RETIRARON con el modelo de
            // "familias" y la rama de reuso `Elegir` (0 bytes). No hay familia que
            // listar ni receta que reusar: el cliente sube el original y el servidor
            // deduplica por `sha` (D24 de la 035).
            if ($op === 'usos' || $op === 'usar') {
                throw new \RuntimeException('op:retirada');
            }
            if ($op === 'borrar') {
                // Spec 040 (T020): borrado de GALERIA en dos pasos. Sin `confirmar`, si la
                // imagen esta en carrito o en un pedido, se avisa y NO se borra nada.
                $id = sanitize_text_field(wp_unslash((string)($_POST['id'] ?? '')));
                $item = sanitize_text_field(wp_unslash((string)($_POST['item_key'] ?? '')));
                $confirmar = ((int)($_POST['confirmar'] ?? 0) === 1);
                $identidadB = $this->biblioteca_identidad();
                $uidB = (int)($identidadB['uid'] ?? 0);
                $sesionB = $this->sesion();
                $refs = $sesionB->referencias_en_carrito_o_pedidos($sid, $id, (string)$uidB);
                $totalRefs = (int)$refs['carrito'] + (int)$refs['pedidos'];
                if ($totalRefs > 0 && !$confirmar) {
                    wp_send_json_success([
                        'id' => $id,
                        'requiere_confirmacion' => true,
                        'referencias' => $refs,
                    ]);
                }
                $res = $sesionB->borrar_imagen_galeria($sid, $id, (string)$uidB);
                // Si el borrado vino de un item concreto, su fila tambien se quita.
                $filas = 0;
                if ($item !== '') {
                    $filaB = $sesionB->borrar_original_item($sid, $item, $id);
                    $filas = (int)$filaB['filas'];
                }
                wp_send_json_success([
                    'id' => $id,
                    'borrado' => (bool)$res['borrado'],
                    'archivo' => (bool)$res['archivo'],
                    'catalogo' => (bool)$res['catalogo'],
                    'filas' => $filas,
                    'referencias' => $refs,
                ]);
            }
            throw new \RuntimeException('op:invalido');
        } catch (\Throwable $e) {
            wp_send_json_error('api:biblioteca:' . $e->getMessage());
        }
    }

    /**
     * Sirve los bytes de la imagen pedida (spec 030, D14; spec 039 D5): la subida de la
     * RANURA (`item_key` + `id`, validada contra el manifest) o la imagen del `listar`
     * (solo `id`, re-resuelta contra el escaneo del comprador). Se retiro la variante
     * por `madre`: el modelo "familias" murio.
     * `Cache-Control: private` + `ETag` para que el navegador la cachee (por eso navegar
     * el visor no vuelve a descargar).
     */
    public function biblioteca_ruta_imagen($sid)
    {
        $param = static function ($k) {
            return sanitize_text_field(wp_unslash((string)($_REQUEST[$k] ?? '')));
        };
        $ruta = '';
        $item = $param('item_key');
        $id = $param('id');
        $sesion = $this->sesion();
        if ($item !== '' && $id !== '') {
            $rutas = $sesion->resolver_subidas($sid, $item, [$id]);
            $ruta = isset($rutas[$id]) ? (string)$rutas[$id] : '';
        } elseif ($id !== '') {
            // Spec 040 (T010): variante por `id` (la del `listar`), resuelta en O(1) por
            // la cadena de la IDENTIDAD: cliente -> `orders/{uid}/uploads`; invitado ->
            // `tmp/sesion-{sid}/uploads`. Solo sirvo una imagen QUE SEA SUYA.
            $identidad = $this->biblioteca_identidad();
            $uid = (int)($identidad['uid'] ?? 0);
            $ruta = (string)$sesion->resolver_original($id, (string)$uid, $sid);
            if ($ruta === '') {
                throw new \RuntimeException('foto:ajena');
            }
        }
        if ($ruta === '' || !is_file($ruta)) {
            throw new \RuntimeException('imagen:ausente');
        }
        return $ruta;
    }

    /** Mime por EXTENSION del archivo (spec 030: el Content-Type que se perdia). */
    public function biblioteca_mime_de($ruta)
    {
        $ext = strtolower((string)pathinfo((string)$ruta, PATHINFO_EXTENSION));
        $tipos = ['webp' => 'image/webp', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif'];
        return isset($tipos[$ext]) ? $tipos[$ext] : 'application/octet-stream';
    }

    /**
     * Sirve los bytes de una imagen (D14). La RESOLUCION vive en
     * `biblioteca_ruta_imagen()` (publica: el arnes la ejercita sin `exit`).
     */
    private function biblioteca_servir_imagen($sid)
    {
        $ruta = $this->biblioteca_ruta_imagen($sid);
        // D14: sin miniaturas derivadas: la imagen de la familia, cacheada por el navegador.
        header('Cache-Control: private, max-age=604800');
        header('ETag: "' . sha1((string)@filemtime($ruta) . '-' . (int)@filesize($ruta)) . '"');
        $mime = $this->biblioteca_mime_de($ruta);
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . (int)@filesize($ruta));
        readfile($ruta);
        exit;
    }

    /**
     * Spec 040 (T016): sirve la MINIATURA de una imagen del comprador.
     *
     * Es `{id}-80x80.webp`, JUNTO al original (la escribe `guardar_subida`; si falta,
     // se genera aca). Misma politica de acceso que `op=imagen`: `biblioteca_ruta_imagen()`
     * solo resuelve archivos QUE SEAN SUYOS.
     */
    private function biblioteca_servir_miniatura($sid)
    {
        $ruta = $this->biblioteca_ruta_imagen($sid);
        $uploads = $this->pmu_uploads();
        $destino = $uploads->miniatura_ruta($ruta, 80);
        $bytes = is_file($destino) ? (string)@file_get_contents($destino) : '';
        if ($bytes === '') {
            // Primera vez (datos viejos) o cache borrado: se genera y se conserva.
            $bytes = $uploads->miniatura_generar($ruta, 80);
        }
        if ($bytes === '') {
            // Sin GD o imagen ilegible: se sirve el original (nunca un 500).
            $this->biblioteca_servir_imagen($sid);
            return;
        }
        header('Cache-Control: private, max-age=604800');
        header('ETag: "' . sha1($bytes) . '"');
        header('Content-Type: image/webp');
        header('Content-Length: ' . strlen($bytes));
        echo $bytes;
        exit;
    }

    /** URL publica de un archivo de `uploads/` (con cache-busting por mtime). */
    private function url_escudo_media($rutaAbsoluto)
    {
        $base = wp_upload_dir();
        $baseDir = rtrim(str_replace('\\', '/', (string) $base['basedir']), '/') . '/';
        $rel = str_replace('\\', '/', (string) $rutaAbsoluto);
        if (strpos($rel, $baseDir) !== 0) {
            return '';
        }
        $rel = substr($rel, strlen($baseDir));
        $url = trailingslashit((string) $base['baseurl']) . $rel;
        $mtime = @filemtime($rutaAbsoluto);
        if ($mtime) {
            $url .= (strpos($url, '?') === false ? '?' : '&') . 'v=' . (int) $mtime;
        }
        return $url;
    }

    /**
     * T015: valida el add-to-cart de un producto vinculado: exige draft vigente
     * (pmu_sid + pmu_item_key con manifest del mismo PDF y previews ok/omisible).
     * Sin Woo o sin vinculacion no interviene (devuelve $valido sin tocar nada).
     */
    public function carrito_validar($valido, $product_id, $cantidad, $variacion = 0)
    {
        if (!$valido || !function_exists('wc_get_product')) {
            return $valido;
        }
        // Spec 005 (FR-1.3): el producto tiene LISTA de PDFs; sin ninguno
        // ofrecible el handler no interviene (004 intacto).
        $panelProducto = $this->panel_producto($product_id);
        if (!$panelProducto) {
            return $valido;
        }
        $pdf = (string)$panelProducto['pdfs'][0]['pdf'];
        $sid = isset($_POST['pmu_sid']) ? sanitize_text_field(wp_unslash((string)$_POST['pmu_sid'])) : '';
        $item = isset($_POST['pmu_item_key']) ? sanitize_text_field(wp_unslash((string)$_POST['pmu_item_key'])) : '';
        if ($sid === '' || $item === '') {
            // US3 (T018/T019): sin draft previo y TODOS los PDFs son omisibles,
            // se crea el item con estado omisible y los valores del panel.
            if (!empty($panelProducto['preview_omisible'])) {
                try {
                    $sesion = $this->sesion();
                    $sid = $sesion->sid_actual();
                    // Spec 005 (T009): snapshot saneado desde el POST (o los PDFs
                    // activos del producto cuando el navegador no declara nada).
                    $snapshot = $this->snapshot_item($product_id, $panelProducto);
                    if (!$snapshot['pdfs']) {
                        throw new \RuntimeException('motor:sesion:snapshot:vacio');
                    }
                    $item = $sesion->crear_draft($sid, $snapshot['pdfs']);
                    $manifest = $sesion->leer_manifest($sid, $item);
                    if (is_array($manifest)) {
                        $crudos = isset($_POST['pmu_valores']) ? json_decode(wp_unslash((string)$_POST['pmu_valores']), true) : [];
                        $manifest['valores'] = $this->valores_sanitizados($crudos, $panelProducto['campos'])
                            ?: new \stdClass();
                        $manifest['preview_estado'] = PMU_Sesion::ESTADO_OMISIBLE;
                        $manifest['pdfs_descartados'] = $snapshot['descartados'];
                        $sesion->guardar_manifest($sid, $item, $manifest);
                        // Spec 022 (D2/D4): el `min` de las ranuras manda tambien
                        // en el camino omisible (sin vista previa): se valida
                        // contra los archivos REALES del item.
                        $errMin = $this->minimos_error($manifest);
                        if ($errMin !== '') {
                            if (function_exists('wc_add_notice')) {
                                wc_add_notice($errMin, 'error');
                            }
                            return false;
                        }
                    }
                    $_POST['pmu_sid'] = $sid;
                    $_POST['pmu_item_key'] = $item;
                    $this->item_draft_valido = ['sid' => $sid, 'item_key' => $item];
                    return true;
                } catch (\Throwable $e) {
                    // cae al aviso habitual (nunca bloquea por error de datos)
                }
            }
            if (function_exists('wc_add_notice')) {
                wc_add_notice('Completa tu personalizacion antes de agregar al carrito.', 'error');
            }
            return false;
        }
        try {
            $sesion = $this->sesion();
            $manifest = $sesion->leer_manifest($sid, $item);
            $delProducto = [];
            foreach ($panelProducto['pdfs'] as $asoc) {
                $delProducto[] = (string)$asoc['pdf'];
            }
            $enItem = is_array($manifest) ? array_map('strval', (array)($manifest['pdfs'] ?? [])) : [];
            if (empty($enItem) || !array_intersect($enItem, $delProducto)) {
                throw new \RuntimeException('motor:sesion:item:ausente');
            }
            // El visto bueno ES agregar al carrito (no un estado previo): el
            // `preview_estado=ok` solo se marca en carrito_promover(), que corre
            // en woocommerce_add_to_cart, es decir DESPUES de esta validacion
            // (woocommerce_add_to_cart_validation). Exigirlo aca bloqueaba el
            // primer intento siempre (estado sin_vista) y recargaba la ficha con
            // los campos en blanco. Con que el draft exista y sea del producto,
            // la venta sigue; el ok/omisible queda como registro para el admin.
            // Spec 005 (T009/D7): con declaracion del navegador el snapshot se
            // REEMPLAZA (nunca se fusiona con el anterior).
            $declarados = $this->pdfs_declarados();
            if ($declarados !== null) {
                $snapshot = $this->sanear_pdfs_declarados($product_id, $declarados);
                if (!$snapshot['pdfs']) {
                    throw new \RuntimeException('motor:sesion:snapshot:vacio');
                }
                $manifest['pdfs'] = $snapshot['pdfs'];
                $manifest['pdfs_descartados'] = $snapshot['descartados'];
                $sesion->guardar_manifest($sid, $item, $manifest);
                $sesion->pool_filtrar_pdfs($sid, $item, $snapshot['pdfs']);
            }
            // spec 049 (fix): el minimo se valida contra los ids que el navegador DECLARA AHORA
            // (pmu_valores), no contra manifest.valores (que la vista previa no
            // actualiza en productos omisibles ni antes de terminar). El gate sigue
            // siendo el archivo real: minimos_faltantes cuenta los ids con subida real.
            $crudosVal = isset($_POST['pmu_valores']) ? json_decode(wp_unslash((string)$_POST['pmu_valores']), true) : null;
            if (is_array($crudosVal)) {
                $manifest['valores'] = $this->valores_sanitizados($crudosVal, $panelProducto['campos']) ?: new \stdClass();
                $sesion->guardar_manifest($sid, $item, $manifest);
            }
            // Spec 022 (D2/D4): el `min` de las ranuras FRENA la compra. El
            // navegador declara el total exigido por campo (`pmu_minimos`) y aca
            // se cuenta lo REAL: los ids del campo que tienen archivo en el
            // item. El servidor no puede leer las ranuras (viven en el
            // `campo.js` y PHP no evalua JS), asi que no confia en "cuantas
            // subi": confia en el `min` y cuenta los archivos.
            $errMin = $this->minimos_error($manifest);
            if ($errMin !== '') {
                if (function_exists('wc_add_notice')) {
                    wc_add_notice($errMin, 'error');
                }
                return false;
            }
            $this->item_draft_valido = ['sid' => $sid, 'item_key' => $item];
        } catch (\Throwable $e) {
            if (function_exists('wc_add_notice') && strpos($e->getMessage(), 'motor:sesion:item:ausente') === false) {
                wc_add_notice('Tu personalizacion ya no es valida: genera la vista previa nuevamente.', 'error');
            }
            return false;
        }
        return true;
    }

    /**
     * Spec 022 (D3): total exigido por campo declarado por el navegador
     * (`pmu_minimos = {campo_id: min_total}`). Se sanea y acota: un valor
     * absurdo no puede bloquear la venta para siempre. Sin declaracion (o sin
     * JS) devuelve [] y no se bloquea nada (D5).
     */
    private function minimos_declarados()
    {
        if (!isset($_POST['pmu_minimos'])) {
            return [];
        }
        $crudos = json_decode(wp_unslash((string)$_POST['pmu_minimos']), true);
        if (!is_array($crudos)) {
            return [];
        }
        $out = [];
        foreach ($crudos as $cid => $n) {
            $cid = (int)$cid;
            $n = (int)$n;
            if ($cid < 1 || $n < 1) {
                continue;   // 0 = el campo no exige nada
            }
            $out[$cid] = min($n, 50);   // cap: 50 fotos por campo
        }
        return $out;
    }

    /**
     * Spec 022 (D4): cuantas fotos FALTAN de verdad. Cuenta los ids del campo
     * (`manifest.valores[cid].valor`) que tienen archivo REAL en el item
     * (`manifest.subidas[]`): un id sin archivo no cuenta. Asi el servidor
     * nunca depende del conteo que declara el navegador.
     */
    private function minimos_faltantes(array $manifest, array $minimos)
    {
        $subidas = [];
        foreach ((array)($manifest['subidas'] ?? []) as $fila) {
            if (is_array($fila) && isset($fila['id'])) {
                $subidas[(string)$fila['id']] = true;
            }
        }
        $valores = isset($manifest['valores']) && is_array($manifest['valores']) ? $manifest['valores'] : [];
        $faltan = 0;
        foreach ($minimos as $cid => $exigido) {
            $par = $valores[(string)$cid] ?? $valores[(int)$cid] ?? null;
            $ids = is_array($par) && isset($par['valor']) ? $par['valor'] : [];
            if (!is_array($ids)) {
                $ids = $ids === '' ? [] : [$ids];
            }
            $reales = 0;
            foreach ($ids as $id) {
                if (isset($subidas[(string)$id])) {
                    $reales++;
                }
            }
            if ($reales < $exigido) {
                $faltan += ($exigido - $reales);
            }
        }
        return $faltan;
    }

    /**
     * Spec 022 (D2): mensaje de error del `min` (o '' si esta completo). Usa la
     * declaracion del navegador + el conteo real de archivos del item.
     */
    private function minimos_error(array $manifest)
    {
        $minimos = $this->minimos_declarados();
        if (!$minimos) {
            return '';
        }
        $faltan = $this->minimos_faltantes($manifest, $minimos);
        if ($faltan < 1) {
            return '';
        }
        return 'Faltan ' . (int)$faltan . ' foto(s) en tu personalizacion: cargalas antes de continuar.';
    }

    /**
     * T015: meta canonica del item (solo si la validacion encontro el draft
     * vigente): sid/item_key/unique_key (uuid, evita fusion de lineas Woo).
     */
    public function carrito_agregar($datos, $product_id, $variacion, $cantidad)
    {
        // Con Woo, la validacion detecta el draft; sin Woo (shortcode/manuales),
        // el draft viaja por el POST (mismo contrato).
        $sid = (string)(!empty($this->item_draft_valido['sid']) ? $this->item_draft_valido['sid'] : (isset($_POST['pmu_sid']) ? sanitize_text_field(wp_unslash((string)$_POST['pmu_sid'])) : ''));
        $item = (string)(!empty($this->item_draft_valido['item_key']) ? $this->item_draft_valido['item_key'] : (isset($_POST['pmu_item_key']) ? sanitize_text_field(wp_unslash((string)$_POST['pmu_item_key'])) : ''));
        if ($sid === '' || $item === '' || !is_array($datos)) {
            return $datos;
        }
        $datos['pmu_sid'] = $sid;
        $datos['pmu_item_key'] = $item;
        $datos['unique_key'] = $this->sesion_uuid_publico();
        return $datos;
    }

    /* ==================== Pedido y descarga (spec 004, T022/T023) ==================== */

    /**
     * RC4.6.14: log de diagnostico del ciclo del pedido. Bajo volumen (solo se
     * llama en los caminos de fallo) y fail-safe: nunca tumba el checkout ni la
     * promocion. Escribe una linea en `uploads/pmu/pmu-pedidos.log`.
     */
    private function log_pedido($mensaje)
    {
        try {
            $dir = $this->pmu_uploads()->dir_pmu();
            if (!is_dir($dir) || !wp_is_writable($dir)) {
                return;
            }
            $linea = sprintf(
                "[%s] %s\n",
                gmdate('Y-m-d H:i:s'),
                (string)$mensaje
            );
            @file_put_contents($dir . DIRECTORY_SEPARATOR . 'pmu-pedidos.log', $linea, FILE_APPEND | LOCK_EX);
        } catch (\Throwable $e) {
            // El log jamas debe romper el flujo.
        }
    }

    /* ==================== Entrega por el tema Muy Únicos (spec 017, D1/D6) ==================== */

    /**
     * RC4.6.15 / spec 017 (D1): detecta el tema Muy Únicos por CAPACIDAD, no por
     * slug. `mu_update_item_files()` es la helper real del tema
     * (`inc/orders-files.php`); si existe, el tema puede entregar `_urls_files`
     * (email + mi-cuenta/descargas/). Cacheada para no repetir el chequeo.
     */
    private function tema_muyunicos_activo()
    {
        if ($this->tema_muyunicos_cache === null) {
            $this->tema_muyunicos_cache = function_exists('mu_update_item_files');
        }
        return $this->tema_muyunicos_cache;
    }

    /**
     * Spec 017 (D3/FR-002): URL de descarga protegida del PDF de un item, servida
     * por el endpoint propio (con order_key), NO una ruta cruda de uploads/.
     */
    private function url_descarga_pdf($order_id, $item_key, $pdf, $order_key)
    {
        return add_query_arg([
            'action' => 'personalizador_pdf_item_descargar',
            'order_id' => (int)$order_id,
            'item_key' => (string)$item_key,
            'pdf' => (string)$pdf,
            'clave' => (string)$order_key,
        ], admin_url('admin-post.php'));
    }

    /**
     * Spec 017 (D2/D5/FR-001/FR-005): publica las URLs de descarga del item en la
     * meta `_urls_files` del order item (el contrato del tema). AGREGA sin pisar
     * (idempotente: no duplica ni borra archivos que el admin subio a mano). Usa
     * la API estandar de Woo, no el interno del tema. Fail-safe: si el tema no
     * esta activo o algo falla, no hace nada (el plugin entrega por su via propia).
     */
    private function publicar_urls_files($order, $item_key, array $pdfs, $order_key)
    {
        if (!$this->tema_muyunicos_activo() || !$pdfs
            || !$order || !method_exists($order, 'get_items') || !method_exists($order, 'get_id')) {
            return;
        }
        try {
            foreach ($order->get_items() as $lineItem) {
                if (!method_exists($lineItem, 'get_meta')
                    || (string)$lineItem->get_meta('_pmu_item_key') !== (string)$item_key) {
                    continue;
                }
                $files = $lineItem->get_meta('_urls_files', true);
                if (!is_array($files)) {
                    $files = [];
                }
                $cambio = false;
                foreach ($pdfs as $pdf) {
                    $pdf = $this->pmu_uploads()->nombre_seguro((string)$pdf, 'descarga');
                    $url = $this->url_descarga_pdf((int)$order->get_id(), $item_key, $pdf, $order_key);
                    if (!in_array($url, $files, true)) {
                        $files[] = $url;
                        $cambio = true;
                    }
                }
                if ($cambio) {
                    $lineItem->update_meta_data('_urls_files', $files);
                    if (method_exists($lineItem, 'save')) {
                        $lineItem->save();
                    }
                }
                return; // un solo line item por item_key
            }
        } catch (\Throwable $e) {
            $this->log_pedido(sprintf(
                'tema:publicar:falla order=%d item=%s err=%s',
                (int)$order->get_id(),
                (string)$item_key,
                $e->getMessage()
            ));
        }
    }

    /**
     * Spec 017 (D4/FR-001/FR-006): con el tema activo, tras promover el item
     * genera el PDF desde el pool y publica la URL en `_urls_files`. Idempotente
     * (reusado por pedido_promover en cada cambio de estado y por el boton
     * "Generar PDF" del pedido via `MuyUnicos_PDF_Generator`). Fail-safe (FR-007):
     * una generacion fallida no tumba la promocion.
     */
    public function entregar_por_tema($order, $item_key)
    {
        if (!$this->tema_muyunicos_activo() || !$order || !method_exists($order, 'get_id')) {
            return;
        }
        try {
            $oid = (int)$order->get_id();
            // Spec 035 (D5): el arbol es por cliente y el pedido lo conoce.
            $cliente = (string)(int)$order->get_customer_id();
            $manifest = $this->manifest_item($cliente, $oid, (string)$item_key);
            $pdfs = is_array($manifest) ? array_values((array)($manifest['pdfs'] ?? [])) : [];
            if (!$pdfs) {
                return;
            }
            // Genera/reusa el PDF final de cada PDF aceptado del snapshot.
            $rutas = $this->item_generar_pdfs($cliente, $oid, (string)$item_key);
            $aceptados = [];
            foreach ($pdfs as $pdf) {
                $seguro = $this->pmu_uploads()->nombre_seguro((string)$pdf, 'descarga');
                if (isset($rutas[$seguro])) {
                    $aceptados[] = $seguro;
                }
            }
            $orderKey = method_exists($order, 'get_order_key') ? (string)$order->get_order_key() : '';
            $this->publicar_urls_files($order, (string)$item_key, $aceptados, $orderKey);
        } catch (\Throwable $e) {
            $this->log_pedido(sprintf(
                'tema:entregar:falla order=%d item=%s err=%s',
                (int)$order->get_id(),
                (string)$item_key,
                $e->getMessage()
            ));
        }
    }
    /**
     * Spec 018: congela los bonus del PDF en el line item (meta `_pmu_bonus`).
     * Lee `config.json:bonus[]` de cada PDF del snapshot del item y guarda
     * [{titulo, url}] con la URL ya resuelta (relativa a bonus/ del PDF o
     * absoluta). Congelado = no cambia si el admin edita los bonus despues.
     * El tema los lista junto a "Archivos Disponibles" (email + gracias +
     * mi-cuenta/descargas/) con la misma regla de entrega inmediata. No usa
     * el tema (funciona sin el): el listado propio los muestra igual.
     * Idempotente y fail-safe: nunca tumba la promocion.
     */
    public function congelar_bonus_item($order, $lineItem, $order_id, $item_key)
    {
        try {
            if (!is_object($lineItem) || !method_exists($lineItem, 'get_meta')
                || !method_exists($lineItem, 'update_meta_data')) {
                return;
            }
            $cliente = (is_object($order) && method_exists($order, 'get_customer_id'))
                ? (string)(int)$order->get_customer_id() : '';
            $manifest = $this->manifest_item($cliente, (int)$order_id, (string)$item_key);
            $pdfs = is_array($manifest) ? array_values((array)($manifest['pdfs'] ?? [])) : [];
            if (!$pdfs) {
                return;
            }
            $bonus = [];
            // Titulos por defecto de la libreria (dinamicos): solo se leen si
            // algun PDF usa filas con `archivo` (o legado) y titulo vacio.
            $lib = null;
            foreach ($pdfs as $pdf) {
                $pdf = $this->pmu_uploads()->nombre_seguro((string)$pdf, 'bonus_congelar');
                try {
                    $cfg = $this->pmu_uploads()->leer_config($pdf);
                } catch (\Throwable $e) {
                    continue;
                }
                foreach ((array)($cfg['bonus'] ?? []) as $b) {
                    if (!is_array($b)) {
                        continue;
                    }
                    $titulo = trim((string)($b['titulo'] ?? ''));
                    $archivo = trim((string)($b['archivo'] ?? ''));
                    $url = trim((string)($b['url'] ?? ''));
                    if ($archivo !== '') {
                        // Libreria global: resuelve URL y, si no hay titulo
                        // propio, el titulo por defecto del catalogo (4.7.0).
                        if ($lib === null) {
                            $lib = $this->pmu_uploads()->bonus_lista();
                        }
                        if (!isset($lib[$archivo])) {
                            continue; // el archivo fue borrado de la libreria
                        }
                        $url = $lib[$archivo]['url'];
                        if ($titulo === '') {
                            $titulo = $lib[$archivo]['titulo'];
                        }
                    } elseif ($url !== '' && !preg_match('#^https?://#i', $url)) {
                        // Spec 020 (B5): el layout viejo `pdfs/{nombre}/bonus/` ya
                        // NO se migra. Una `url` relativa se resuelve por el nombre
                        // de archivo contra la biblioteca global; si el archivo no
                        // esta, la fila se descarta.
                        if ($lib === null) {
                            $lib = $this->pmu_uploads()->bonus_lista();
                        }
                        $base = basename(str_replace('\\', '/', $url));
                        if (!isset($lib[$base])) {
                            continue; // el archivo ya no existe: se salta
                        }
                        $url = $lib[$base]['url'];
                        if ($titulo === '') {
                            $titulo = $lib[$base]['titulo'];
                        }
                    } elseif ($url !== '') {
                        // URL externa: con titulo vacio usamos el nombre del archivo.
                        if ($titulo === '') {
                            $titulo = (string)pathinfo((string)basename(str_replace('\\', '/', $url)), PATHINFO_FILENAME);
                        }
                    } else {
                        continue; // sin archivo ni url: fila inutil
                    }
                    if ($titulo === '') {
                        continue;
                    }
                    $bonus[] = ['titulo' => substr($titulo, 0, 80), 'url' => substr($url, 0, 500), 'pdf' => $pdf];
                }
            }
            // Deduplica por URL (N PDFs pueden traer el mismo bonus).
            $vistos = [];
            $unicos = [];
            foreach ($bonus as $b) {
                if (isset($vistos[$b['url']])) {
                    continue;
                }
                $vistos[$b['url']] = true;
                $unicos[] = $b;
            }
            $lineItem->update_meta_data('_pmu_bonus', array_values($unicos));
        } catch (\Throwable $e) {
            $this->log_pedido(sprintf(
                'bonus:congelar:falla order=%d item=%s err=%s',
                (int)$order_id,
                (string)$item_key,
                $e->getMessage()
            ));
        }
    }



    /**
     * T022: al crearse el pedido se copia la meta del item y se hace el staging
     * (`orders/{cliente}/{order_id}/{item_key}/`). Fail-safe: nunca tumba el checkout.
     */
    public function pedido_item_crear($item, $clave, $values, $order = null)
    {
        if (!is_object($item)) {
            return;
        }
        // RC4.6.14 (identidad robusta): el checkout es OTRO request HTTP donde
        // Woo restaura el carrito de su sesion y los custom cart data
        // (pmu_sid / pmu_item_key) NO siempre sobreviven. Confiar en $values
        // dejaba este handler en un return temprano SILENCIOSO: sin staging, sin
        // _pmu_items, y el pedido nunca llegaba a orders/ (no aparecia en la
        // pestaña Pedidos ni en descargas). Ahora la identidad sale de la cookie
        // (norma spec 014) y el item_key se resuelve por manifest existente.
        //
        // RC4.6.17: el cart_item_key que reporta el checkout NO siempre coincide
        // con el nombre de la carpeta que dejo carrito_promover (Woo recalcula el
        // hash del item en el checkout). Por eso NO adivinamos el nombre:
        // resolver_item_checkout prueba los candidatos directos y, si ninguno
        // resuelve, escanea la sesion y toma el item real por su manifest.
        // Devuelve el NOMBRE REAL de la carpeta, que es el que se guarda en
        // _pmu_item_key para que pedido_promover promueva (no depende del rename).
        $sesion = $this->sesion();
        $sid = $sesion->sid_actual();
        $candidatos = array_values(array_unique(array_filter([
            (string)$clave,
            (string)($values['pmu_item_key'] ?? ''),
        ], static function ($c) { return $c !== '' && $c !== '0'; })));
        $resuelto = $sesion->resolver_item_checkout($sid, $candidatos);
        $itemKey = (string)($resuelto['item'] ?? '');
        if ($sid === '' || $itemKey === '') {
            $this->log_pedido(sprintf(
                'item_crear:sin_item sid=%s clave=%s valor_item=%s candidatos=%s',
                $sid,
                (string)$clave,
                (string)($values['pmu_item_key'] ?? ''),
                implode(',', $candidatos)
            ));
            return;
        }
        $item->add_meta_data('_pmu_sid', $sid);
        $item->add_meta_data('_pmu_item_key', $itemKey);
        try {
            $manifest = $sesion->leer_manifest($sid, $itemKey);
            $estado = $sesion->estado_preview($sid, $itemKey);
            $item->add_meta_data('_pmu_preview_estado', $estado);
            $item->add_meta_data('_pmu_valores', wp_json_encode((array)($manifest['valores'] ?? [])));
            $item->add_meta_data('_pmu_pdfs', wp_json_encode(array_values((array)($manifest['pdfs'] ?? []))));
            // Spec 005 (T009/T022): auditoria de lo declarado y no aceptado.
            $item->add_meta_data('_pmu_pdfs_descartados', wp_json_encode(array_values((array)($manifest['pdfs_descartados'] ?? []))));
            // Spec 035 (D6): el ciclo es DIRECTO, sin staging. En
            // woocommerce_checkout_create_order_line_item el pedido todavia no
            // tiene ID (get_id() = 0), asi que no se toca el disco: el item vive
            // en la sesion y `pedido_promover()` lo mueve entero al confirmarse
            // el pago, con el `order_id` y el cliente ya reales. La identidad sale
            // de la metadata del item (_pmu_sid/_pmu_item_key), que SI persiste;
            // ya no dependemos de _pmu_items del pedido.
        } catch (\Throwable $e) {
            $this->log_pedido('item_crear:falla ' . $e->getMessage());
        }
    }

    /**
     * Spec 037 (T027): bloque "Diseno" del line item, en el admin y en Mi cuenta.
     *
     * Solo para items del cotizador (`_mu_origen = 'cotizador'`). Muestra el id del
     * diseno y un enlace al ORIGINAL servido por el endpoint del cotizador, que
     * autoriza por pedido (duenio o admin): nunca se expone una ruta absoluta.
     */
    public function pedido_item_diseno_html($item_id, $item, $order)
    {
        if (!is_object($item) || !method_exists($item, 'get_meta')) {
            return;
        }
        // El 3er parametro es el PRODUCTO en `woocommerce_after_order_itemmeta`: el
        // pedido se toma del propio item (y se acepta el que llegue por el otro hook).
        if (!is_object($order) || !method_exists($order, 'get_id') || (int)$order->get_id() < 1) {
            $order = method_exists($item, 'get_order') ? $item->get_order() : null;
        }
        if (!is_object($order)) {
            return;
        }
        // Dedupe: los dos hooks pueden coincidir en la vista del cliente.
        static $pintados = array();
        $firma = (int)$item_id . '-' . (int)$order->get_id();
        if (isset($pintados[$firma])) {
            return;
        }
        $pintados[$firma] = true;
        $cot = $this->cotizador();
        if (!$cot->activo()) {
            return; // fachada apagada: el bloque no se pinta (sin efectos laterales)
        }
        if ((string)$item->get_meta('_mu_origen', true) !== PMU_Cotizador::CONTEXTO) {
            return;
        }
        $diseno = (string)$item->get_meta('_mu_diseno_id', true);
        // Spec 038 (F5d): el bloque ya NO depende de `_mu_diseno_id` (esa meta la
        // escribe el plugin de la calculadora y puede no viajar). Se resuelve el arte
        // por item_key + sid: asi el admin ve el diseño aunque la meta falte.
        $itemKey = (string)$item->get_meta('_pmu_item_key', true);
        $orderId = is_object($order) && method_exists($order, 'get_id') ? (int)$order->get_id() : 0;
        $nonce = wp_create_nonce(PMU_Cotizador::NONCE);
        // Invitado (customer_id = 0): sus archivos quedan en `tmp/` y vencen a los
        // 30 dias. El aviso evita que el admin los busque en `orders/`.
        $invitado = !$this->pmu_uploads()->clave_valida(
            method_exists($order, 'get_customer_id') ? (string)(int)$order->get_customer_id() : ''
        );
        list($tieneDiseno, $causaSin) = $cot->disponible_descarga($orderId, $itemKey);
        $urlImg = admin_url('admin-post.php') . '?action=pmu_cotizador&op=descargar'
            . '&order_id=' . (int)$orderId
            . '&item_key=' . rawurlencode($itemKey)
            . '&_wpnonce=' . rawurlencode($nonce);
        $urlOrig = admin_url('admin-post.php') . '?action=pmu_cotizador&op=descargar&tipo=original'
            . '&order_id=' . (int)$orderId
            . '&item_key=' . rawurlencode($itemKey)
            . '&_wpnonce=' . rawurlencode($nonce);
        $tienePdf = false;
        try {
            $clave = method_exists($order, 'get_customer_id') ? (string)(int)$order->get_customer_id() : '';
            $dir = $this->pmu_uploads()->dir_order($clave, (int)$orderId) . DIRECTORY_SEPARATOR . $itemKey;
            $man = $this->sesion()->leer_manifest_dir($dir);
            $tienePdf = is_array($man) && (array)($man['pdfs'] ?? []) !== [];
        } catch (\Throwable $e) {
            $tienePdf = false;
        }
        $urlPdf = admin_url('admin-post.php') . '?action=personalizador_pdf_item_descargar'
            . '&order_id=' . (int)$orderId
            . '&item_key=' . rawurlencode($itemKey);
        echo '<div class="pmu-diseno-pedido" style="margin-top:6px;font-size:12px;line-height:1.5">'
            . '<strong>Diseno del cotizador</strong><br>';
        if ($tieneDiseno) {
            echo '<a href="' . esc_url($urlImg) . '" target="_blank" rel="noopener">'
                . 'Descargar imagen procesada</a>'
                . ' &middot; <a href="' . esc_url($urlOrig) . '" target="_blank" rel="noopener">'
                . 'Descargar original</a>';
            if ($tienePdf) {
                echo '<br><a href="' . esc_url($urlPdf) . '" target="_blank" rel="noopener">'
                    . 'Descargar PDF listo para imprimir</a>';
            }
        } else {
            echo '<span style="color:#b45309" title="' . esc_attr($causaSin !== '' ? $causaSin : 'sin arte') . '">Este item no tiene diseno (sin arte subido).</span>';
        }
        echo '<br><span style="color:#64748b">';
        if ($diseno !== '') { echo 'diseno ' . esc_html($diseno) . ' &middot; '; }
        echo 'item ' . esc_html($itemKey) . '</span>';
        if ($invitado) {
            echo '<br><span style="color:#b45309">Invitado: sin carpeta de cliente. '
                . 'Los archivos quedan en tmp/ y vencen a los 30 dias.</span>';
        }
        echo '</div>';
    }

    /**
     * Miniatura del item del cotizador en el CARRITO (spec 038, F5h).
     *
     * Muestra el mockup ya aprobado (preview 300x300): primero el que mando el
     * bundle (`calculator_data.diseno.previa`), si no el `mockup-*.webp` del item.
     * Al clickear abre el visor del tema (la imagen ya esta en el DOM: 0 peticiones).
     *
     * @param  string $nombre    HTML del nombre (viene del plugin del carrito).
     * @param  array  $cart_item Item del carrito.
     * @return string
     */
    public function carrito_miniaturas($nombre, $cart_item)
    {
        if (!is_array($cart_item)) {
            return $nombre;
        }
        $previa = '';
        $calc = (isset($cart_item['calculator_data']) && is_array($cart_item['calculator_data']))
            ? $cart_item['calculator_data'] : array();
        $dis = (isset($calc['diseno']) && is_array($calc['diseno'])) ? $calc['diseno'] : array();
        if (!empty($dis['previa']) && is_string($dis['previa'])) {
            $previa = (string)$dis['previa'];
        }
        $sid = isset($cart_item['pmu_sid']) ? (string)$cart_item['pmu_sid'] : '';
        $item = isset($cart_item['pmu_item_key']) ? (string)$cart_item['pmu_item_key'] : '';
        // Respaldo: el mockup guardado en el item (el bundle pudo no mandarlo).
        // Spec 038 (T116-bis): si el bundle mando `mockupId`, la URL es exacta.
        if ($previa === '' && !empty($dis['mockupId']) && is_string($dis['mockupId']) && $sid !== '' && $item !== '') {
            try {
                $previa = $this->cotizador()->url_item_publica($sid, $item, (string) $dis['mockupId']);
            } catch (\Throwable $e) {
                $previa = '';
            }
        }
        if ($previa === '' && $sid !== '' && $item !== '') {
            try {
                $dir = $this->pmu_uploads()->dir_sesion_item($sid, $item);
                foreach ((array)glob($dir . DIRECTORY_SEPARATOR . 'mockup-*.webp') as $ruta) {
                    $previa = $this->cotizador()->url_item_publica($sid, $item, basename($ruta));
                    break;
                }
            } catch (\Throwable $e) {
                $previa = '';
            }
        }
        if ($previa === '') {
            return $nombre;   // sin mockup: no se agrega nada
        }
        if (function_exists('mu_galeria_encolar')) {
            mu_galeria_encolar();   // motor del tema para el visor del carrito
        }
        static $script = false;
        if (!$script) {
            $script = true;
            add_action('wp_footer', function () {
                echo '<script>(function(){document.addEventListener("click",function(e){'
                    . 'var b=e.target&&e.target.closest?e.target.closest(".pmu-cart-thumb"):null;'
                    . 'if(!b)return;var u=b.getAttribute("data-pmu-url")||"";'
                    . 'if(!u)return;'
                    . 'if(window.MU&&typeof window.MU.visor==="function"){e.preventDefault();'
                    . 'window.MU.visor({items:[{url:u}],titulo:"Tu diseno",tono:"claro"});}'
                    . '});})();</script>';
            });
        }
        return $nombre . '<div class="pmu-cart-thumbs" style="display:flex;gap:6px;margin-top:6px">'
            . '<button type="button" class="pmu-cart-thumb" data-pmu-url="' . esc_url($previa) . '"'
            . ' aria-label="Ver tu diseno" style="padding:0;border:1px solid #e2e8f0;border-radius:8px;background:#fff;cursor:zoom-in;overflow:hidden">'
            . '<img src="' . esc_url($previa) . '" alt="Tu diseno" width="56" height="56"'
            . ' style="display:block;width:56px;height:56px;object-fit:cover" /></button></div>';
    }

    /**
     * Miniaturas del item del cotizador en el carrito (hook).
     *
     * @param string $nombre    HTML del nombre.
     * @param array  $cart_item Item del carrito.
     * @param string $key       Clave del item.
     * @return string
     */
    public function carrito_miniaturas_hook($nombre, $cart_item, $key = '')
    {
        return $this->carrito_miniaturas($nombre, $cart_item);
    }
    /**
     * Spec 035 (D6): al confirmarse el pago, cada item personalizado se MUEVE de
     * la sesion al entregable (`orders/{clave}/{order_id}/{item_key}/`), junto con
     * sus originales (`orders/{clave}/uploads/`). Ya no hay staging: el item esta
     * completo desde la vista previa. Idempotente y reintentable en cada cambio de
     * estado.
     */
    public function pedido_promover($order_id)
    {
        if (!function_exists('wc_get_order')) {
            return;
        }
        $order = wc_get_order($order_id);
        if (!$order || !method_exists($order, 'get_items')) {
            return;
        }
        $sesion = $this->sesion();
        // Spec 035 (D5): el arbol es por CLIENTE. Sin cliente (invitado: id 0) no
        // hay carpeta, asi que NO se promueve y queda la causa VISIBLE en el log.
        // El pedido se recupera re-guardando el estado cuando el cliente se cree.
        $clave = method_exists($order, 'get_customer_id')
            ? (string)(int)$order->get_customer_id() : '';
        if (!$this->pmu_uploads()->clave_valida($clave)) {
            $this->log_pedido(sprintf(
                'promover:sin-cliente order=%d (invitado: no se promueve)',
                (int)$order_id
            ));
            return;
        }
        $cambios = false;
        // RC4.6.16: la identidad sale de cada LINE ITEM (_pmu_sid/_pmu_item_key),
        // que persiste de forma confiable. Ya NO dependemos de _pmu_items del
        // pedido (que en el checkout podia quedar vacio o con la clave fantasma
        // 0). Asi se cubre el historico: pedidos creados con 4.6.14 cuyo _pmu_items
        // quedo corrupto igual promueven, y se recuperan al re-guardar el estado.
        foreach ($order->get_items() as $lineItem) {
            if (!method_exists($lineItem, 'get_meta')) {
                continue;
            }
            $itemKey = (string)$lineItem->get_meta('_pmu_item_key', true);
            $sid = (string)$lineItem->get_meta('_pmu_sid', true);
            if ($itemKey === '' || $itemKey === '0' || $sid === '') {
                continue; // no es un item PMU (o clave fantasma): se ignora
            }
            // RC4.6.17: red de seguridad del historico. Si el _pmu_item_key que
            // quedo en el item NO resuelve contra el manifest (p.ej. el checkout
            // guardo un cart_item_key recalculado que no existe en disco, como el
            // #29081), se re-resuelve por sid + scan antes de promover. Asi
            // re-guardar el estado de un pedido viejo lo recupera.
            if (!is_array($sesion->leer_manifest($sid, $itemKey))) {
                $re = $sesion->resolver_item_checkout($sid, [$itemKey]);
                $real = (string)($re['item'] ?? '');
                if ($real !== '' && $real !== $itemKey) {
                    $itemKey = $real;
                    $lineItem->update_meta_data('_pmu_item_key', $real);
                    $cambios = true; // hay metadata del item que persistir
                }
            }
            $oid = (int)$order->get_id();
            // Spec 037 (C3/R7): un item del COTIZADOR no entrega PDF ni congela bonus.
            // Se promueve (item + originales + adopcion de customs) y se saltea el
            // ciclo de entrega, que es lo que ensuciaria el pedido y la consola.
            if ((string)$lineItem->get_meta('_mu_origen', true) === PMU_Cotizador::CONTEXTO) {
                // Enmienda v2: con PLANTILLA el item se entrega como cualquier PDF
                // (cae al camino normal de abajo); sin plantilla no hay que entregar.
                $manCot = $sesion->leer_manifest($sid, $itemKey);
                $pdfsCot = is_array($manCot) ? (array)($manCot['pdfs'] ?? []) : [];
                if (!$pdfsCot) {
                    try {
                        if ($this->cotizador()->promover_linea($oid, $itemKey) !== '') {
                            $cambios = true;
                        }
                    } catch (\Throwable $e) {
                        $this->log_pedido(sprintf(
                            'promover:cotizador order=%d item=%s err=%s',
                            $oid,
                            $itemKey,
                            $e->getMessage()
                        ));
                    }
                    continue;
                }
            }
            try {
                // Spec 035 (D6): SIN staging. El item vive completo en la sesion
                // desde la vista previa, asi que se mueve entero al entregable y
                // sus originales a la carpeta del cliente.
                $sesion->promover_order($oid, $clave, $sid, $itemKey);
                $cambios = true;
                // Spec 017 (D4): con el tema activo, publica el PDF en _urls_files
                // para que email + mi-cuenta/descargas/ los entregue el tema.
                $this->entregar_por_tema($order, $itemKey);
                // Spec 018: congela los bonus del PDF en el line item (_pmu_bonus).
                // Van con el pedido (no cambian si el admin los edita despues) y el
                // tema los lista junto a "Archivos Disponibles".
                $this->congelar_bonus_item($order, $lineItem, $oid, $itemKey);
            } catch (\Throwable $e) {
                // Queda pendiente: se reintenta en el proximo cambio de estado.
                $this->log_pedido(sprintf(
                    'promover:falla order=%d item=%s err=%s',
                    $oid,
                    $itemKey,
                    $e->getMessage()
                ));
            }
        }
        // Refresco defensivo de _pmu_items (por compatibilidad con lecturas viejas);
        // ya no es la fuente de la identidad. Se RECONSTRUYE sin claves fantasma
        // (0 / vacia) para sanear el historico del checkout.
        if ($cambios && method_exists($order, 'get_meta')) {
            $previos = [];
            foreach ($order->get_items() as $lineItem) {
                if (!method_exists($lineItem, 'get_meta')) {
                    continue;
                }
                $ik = (string)$lineItem->get_meta('_pmu_item_key', true);
                if ($ik !== '' && $ik !== '0') {
                    $previos[$ik] = 'entregado';
                }
            }
            $order->update_meta_data('_pmu_items', $previos);
        }
        if ($cambios && method_exists($order, 'save')) {
            $order->save();
        }
    }

    /** Manifest canonico de un item entregado (spec 035: `orders/{clave}/{oid}/{item}/`). */
    private function manifest_item($clave, $order_id, $item_key)
    {
        $order_id = (int)$order_id;
        $motor = $this->pmu_uploads();
        if ($order_id < 1 || !$motor->clave_valida($clave)) {
            return null;
        }
        $item_key = $motor->item_seguro($item_key, 'item_manifest');
        $dir = $motor->dir_order($clave, $order_id) . DIRECTORY_SEPARATOR . $item_key;
        if (!is_dir($dir)) {
            return null;
        }
        $manifest = json_decode((string)@file_get_contents($dir . DIRECTORY_SEPARATOR . 'manifest.json'), true);
        return is_array($manifest) ? $manifest : null;
    }


    /**
     * T023: cada item personalizado aparece como fila de descarga en
     * `mi-cuenta/descargas/` (PDF final; se genera al pedirlo si falta).
     */
    public function descargas_cliente($productos)
    {
        if (!is_array($productos) || !function_exists('wc_get_order')) {
            return $productos;
        }
        // Spec 017 (D5/FR-003): con el tema activo la entrega la hace el tema
        // desde _urls_files (publicado en pedido_promover). No inyectamos fila
        // propia para no duplicar la descarga en mi-cuenta/descargas/.
        if ($this->tema_muyunicos_activo()) {
            return $productos;
        }
        if (!$productos) {
            return $productos;
        }
        $agregadas = [];
        $vistos = [];
        foreach ($productos as $fila) {
            $oid = isset($fila['order_id']) ? (int)$fila['order_id'] : 0;
            if ($oid < 1 || isset($vistos[$oid])) {
                continue;
            }
            $vistos[$oid] = true;
            $order = wc_get_order($oid);
            if (!$order || !method_exists($order, 'get_meta')) {
                continue;
            }
            $itemsPedido = (array)$order->get_meta('_pmu_items');
            // Spec 035 (D5): el arbol es por cliente y el pedido lo conoce.
            $cliente = (string)(int)$order->get_customer_id();
            foreach ($itemsPedido as $itemKey => $estado) {
                try {
                    $manifest = $this->manifest_item($cliente, $oid, (string)$itemKey);
                    $pdfs = is_array($manifest) ? array_values((array)($manifest['pdfs'] ?? [])) : [];
                } catch (\Throwable $e) {
                    continue;
                }
                foreach ($pdfs as $pdf) {
                    $pdf = $this->pmu_uploads()->nombre_seguro((string)$pdf, 'descarga');
                    $agregadas[] = [
                        'download_url' => add_query_arg([
                            'action' => 'personalizador_pdf_item_descargar',
                            'order_id' => $oid,
                            'item_key' => (string)$itemKey,
                            'pdf' => $pdf,
                            'clave' => method_exists($order, 'get_order_key') ? (string)$order->get_order_key() : '',
                        ], admin_url('admin-post.php')),
                        'download_id' => 'pmu-' . $oid . '-' . $itemKey . '-' . $pdf,
                        'product_id' => isset($fila['product_id']) ? (int)$fila['product_id'] : 0,
                        'product_name' => isset($fila['product_name']) ? (string)$fila['product_name'] : 'Personalizado',
                        'download_name' => 'Diseno personalizado - ' . $pdf . '.pdf',
                        'order_id' => $oid,
                        'order_key' => isset($fila['order_key']) ? (string)$fila['order_key'] : '',
                        'downloads_remaining' => '',
                        'access_expires' => null,
                        'file' => '',
                    ];
                }
            }
        }
        return array_merge($productos, $agregadas);
    }

    /**
     * T023: entrega el PDF final del item (idempotente): si ya existe lo sirve;
     * si falta, lo genera con `Motor::procesar_pedido()` desde el pool del item.
     * Autorizado por dueno del pedido o por `order_key` (invitado).
     */
    public function handle_item_descargar()
    {
        if (!function_exists('wc_get_order')) {
            wp_die('WooCommerce no esta activo.');
        }
        $order_id = isset($_GET['order_id']) ? (int)$_GET['order_id'] : 0;
        $itemKey = isset($_GET['item_key']) ? sanitize_text_field(wp_unslash((string)$_GET['item_key'])) : '';
        $pdfSolicitado = isset($_GET['pdf']) ? sanitize_text_field(wp_unslash((string)$_GET['pdf'])) : '';
        $clave = isset($_GET['clave']) ? sanitize_text_field(wp_unslash((string)$_GET['clave'])) : '';
        $order = $order_id > 0 ? wc_get_order($order_id) : null;
        if (!$order || $itemKey === '') {
            wp_die('Descarga no disponible.');
        }
        $itemsPedido = method_exists($order, 'get_meta') ? (array)$order->get_meta('_pmu_items') : [];
        if (!array_key_exists($itemKey, $itemsPedido)) {
            wp_die('Descarga no disponible.');
        }
        $uid = function_exists('get_current_user_id') ? (int)get_current_user_id() : 0;
        $dueno = $uid > 0 && method_exists($order, 'get_customer_id') && (int)$order->get_customer_id() === $uid;
        $porClave = $clave !== '' && method_exists($order, 'get_order_key')
            && hash_equals((string)$order->get_order_key(), $clave);
        // T025: el admin de la consola tambien puede descargar el entregable.
        $esAdmin = function_exists('current_user_can') && current_user_can('manage_options');
        if (!$dueno && !$porClave && !$esAdmin) {
            wp_die('Permiso denegado');
        }
        // Spec 035 (D5): ojo, en este scope `$clave` es la order_key (permiso);
        // el CLIENTE del arbol de pedidos es otro dato.
        $cliente = (string)(int)$order->get_customer_id();
        try {
            $ruta = $this->item_generar_pdf($cliente, $order_id, $itemKey, $pdfSolicitado);
        } catch (\Throwable $e) {
            wp_die('No se pudo preparar la descarga: ' . esc_html($e->getMessage()));
        }
        nocache_headers();
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . basename($ruta) . '"');
        header('Content-Length: ' . (string)filesize($ruta));
        readfile($ruta);
        exit;
    }

    /**
     * Genera (o reusa) todos los PDFs finales del item desde `manifest.pdfs[]`.
     * `manifest.archivos[]` es el indice explicito y cada PDF usa únicamente sus
     * propias filas; nunca se aceptan filas de un PDF descartado.
     *
     * @return array<string,string> mapa pdf => ruta final
     */
    public function item_generar_pdfs($clave, $order_id, $item_key)
    {
        $order_id = (int)$order_id;
        $motor = $this->pmu_uploads();
        if (!$motor->clave_valida($clave)) {
            throw new \RuntimeException('motor:descarga:cliente:invalido');
        }
        $item_key = $motor->item_seguro($item_key, 'item_descarga');
        $dir = $motor->dir_order($clave, $order_id) . DIRECTORY_SEPARATOR . $item_key;
        if (!is_dir($dir)) {
            throw new \RuntimeException('motor:descarga:item:ausente');
        }
        $manifest = json_decode((string)@file_get_contents($dir . DIRECTORY_SEPARATOR . 'manifest.json'), true);
        if (!is_array($manifest) || empty($manifest['pdfs']) || !is_array($manifest['pdfs'])) {
            throw new \RuntimeException('motor:descarga:manifest:invalido');
        }
        $rutas = [];
        $sesionRef = $this->sesion();
        foreach (array_values($manifest['pdfs']) as $pdf) {
            $pdf = $motor->nombre_seguro((string)$pdf, 'item_descarga');
            $salida = $dir . DIRECTORY_SEPARATOR . $pdf . '_procesado.pdf';
            if (!is_file($salida)) {
                // Spec 035 (T024): la foto del comprador se COMPONE aca, desde el
                // ORIGINAL y su receta, y solo si falta (el nombre es el cache).
                $composicion = $sesionRef->materializar_composiciones($clave, '', $dir, $manifest, $pdf);
                $mapa = [];
                // Spec 012 (T027/T025): un grupo puede tener VARIAS filas (una por
                // instancia). Antes se guardaba solo la primera (`isset($mapa[$gid])`
                // saltaba el resto) y el Motor la replicaba. Ahora se juntean
                // ordenadas por `indice` y se pasan como lista: si faltan filas,
                // las instancias sobrantes quedan transparentes, sin bloquear
                // (D17/D18/D19).
                $porIdx = [];
                $refsFaltantes = 0;
                foreach ((array) ($manifest['archivos'] ?? []) as $fila) {
                    if (!is_array($fila) || (string) ($fila['pdf'] ?? '') !== $pdf) {
                        continue;
                    }
                    $gid = strtoupper((string) ($fila['grupo_id'] ?? ''));
                    if ($gid === '') {
                        continue;
                    }
                    // Spec 030 (D13): la fila viene del pool (`file`) o es una REFERENCIA
                    // a otro item/pedido (`ref`, relativo al item). Un `ref` que no
                    // resuelve deja el hueco transparente, pero se cuenta para dar
                    // una causa clara si el grupo queda entero vacio.
                    $refFila = (string) ($fila['ref'] ?? '' );
                    $ruta = '';
                    if ($refFila !== '') {
                        $ruta = $sesionRef->resolver_ref($dir, $refFila);
                    } elseif (!empty($fila['file'])) {
                        $ruta = $dir . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, (string) $fila['file']);
                    }
                    if ($ruta === '' || !is_file($ruta)) {
                        if ($refFila !== '') {
                            $refsFaltantes++;
                        }
                        continue;
                    }
                    $porIdx[$gid][(int) ($fila['indice'] ?? 0)] = $ruta;
                }
                foreach ($porIdx as $gid => $rutasGrupo) {
                    // OJO: la variable de salida se llama `$rutas`; este bucle
                    // usa otro nombre a proposito (pisar `$rutas` devolvia
                    // claves numericas en vez de los nombres de PDF).
                    ksort($rutasGrupo);               // orden de instancia
                    $mapa[$gid] = (count($rutasGrupo) === 1)
                        ? reset($rutasGrupo)
                        : array_values($rutasGrupo);
                }
                if (!$mapa) {
                    if (!empty($refsFaltantes)) {
                        throw new \RuntimeException('motor:descarga:ref:ausente:' . $pdf);
                    }
                    // Spec 035 (T024): la composicion no se pudo materializar (ni
                    // original ni params): causa propia, distinta del pool vacio.
                    if (((int)($composicion['faltantes'] ?? 0)) > 0) {
                        throw new \RuntimeException('motor:original:ausente:' . $pdf);
                    }
                    throw new \RuntimeException('motor:descarga:pool:vacio:' . $pdf);
                }
                $resultado = Motor::procesar_pedido($motor->ruta_pdf($pdf), $mapa);
                if (@file_put_contents($salida, $resultado['bytes']) === false) {
                    throw new \RuntimeException('motor:descarga:pdf:no_escribible:' . $pdf);
                }
            }
            $rutas[$pdf] = $salida;
        }
        return $rutas;
    }

    /** Genera/reusa un PDF concreto; si no se indica, conserva el primer PDF. */
    public function item_generar_pdf($clave, $order_id, $item_key, $pdf = '')
    {
        $rutas = $this->item_generar_pdfs($clave, $order_id, $item_key);
        if ($pdf !== '') {
            $pdf = $this->pmu_uploads()->nombre_seguro((string)$pdf, 'item_descarga');
            if (!isset($rutas[$pdf])) {
                throw new \RuntimeException('motor:descarga:pdf:fuera-snapshot:' . $pdf);
            }
            return $rutas[$pdf];
        }
        $primera = reset($rutas);
        if (!is_string($primera) || $primera === '') {
            throw new \RuntimeException('motor:descarga:manifest:invalido');
        }
        return $primera;
    }

    /**
     * T025: inventario de pedidos completados (`orders/{order_id}/{item_key}/`)
     * para la consola: estado, etiquetas cliente (solo lectura), webps y salida.
     * Lectura tolerante: un item roto se lista con su causa, sin tumbar la seccion.
     */
    public function pedidos_completados()
    {
        $out = [];
        try {
            $raiz = $this->pmu_uploads()->dir_ambito('orders');
        } catch (\Throwable $e) {
            return $out;
        }
        foreach ((array)glob($raiz . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) as $dirClave) {
            $clave = basename($dirClave);
            // Spec 035 (D5): nivel 1 = CLIENTE. `ctype_digit` deja fuera
            // `uploads/` (la carpeta compartida de originales) sin nombrarla.
            if (!ctype_digit($clave) || (int)$clave < 1) {
                continue;
            }
            foreach ((array)glob($dirClave . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) as $dirOrder) {
                if (!ctype_digit(basename($dirOrder))) {
                    continue;
                }
                $order_id = (int)basename($dirOrder);
                if ($order_id < 1) {
                    continue;
                }
                foreach ((array)glob($dirOrder . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) as $dirItem) {
                    $item = basename($dirItem);
                    $manifest = json_decode((string)@file_get_contents($dirItem . DIRECTORY_SEPARATOR . 'manifest.json'), true);
                    $valores = [];
                    $urls = []; // mapa id -> url (spec 030, D23)
                foreach ((array)($manifest['valores'] ?? []) as $cid => $par) {
                    $campo = $this->campo_por_id((int)$cid);
                    $nombreCli = (is_array($campo) && isset($campo['datos']['nombre']))
                        ? (string)$campo['datos']['nombre'] : '';
                    $valores[] = [
                        'titulo' => $nombreCli !== '' ? $nombreCli : ('Campo ' . (int)$cid),
                        'cliente' => (string)($par['cliente'] ?? ''),
                    ];
                }
                $salida = '';
                foreach ((array)glob($dirItem . DIRECTORY_SEPARATOR . '*_procesado.pdf') as $pdfOut) {
                    $salida = basename($pdfOut);
                }
                $out[] = [
                    // Spec 035 (D5): el cliente es parte de la identidad del item.
                    'clave' => (int)$clave,
                    'order_id' => $order_id,
                    'item_key' => $item,
                    'estado' => is_array($manifest) ? (string)($manifest['preview_estado'] ?? 'sin_vista') : 'motor:descarga:manifest:invalido',
                    'pdfs' => is_array($manifest) ? array_values((array)($manifest['pdfs'] ?? [])) : [],
                    // Spec 005 (T010): auditoria de lo declarado y no aceptado.
                    'descartados' => is_array($manifest) ? array_values((array)($manifest['pdfs_descartados'] ?? [])) : [],
                    'archivos' => is_array($manifest) ? count((array)($manifest['archivos'] ?? [])) : 0,
                    'webps' => count((array)glob($dirItem . DIRECTORY_SEPARATOR . 'mockup-*.webp')),
                    'valores' => $valores,
                    'salida' => $salida,
                ];
                }
            }
        }
        usort($out, function ($a, $b) {
            $peso = function ($r) { return ($r['estado'] ?? '') === 'sin_vista' ? 0 : 1; };
            return [$peso($b), $b['order_id']] <=> [$peso($a), $a['order_id']];
        });
        return $out;
    }

    /**
     * T026: regenera el PDF final del item desde el pool vigente (idempotente:
     * borra la salida previa y la rearma con `item_generar_pdf`). Solo admin.
     */
    public function handle_item_regenerar()
    {
        $this->seguridad('personalizador_pdf_item_regenerar');
        $order_id = isset($_POST['order_id']) ? (int)$_POST['order_id'] : 0;
        $item = isset($_POST['item_key']) ? $this->pmu_uploads()->item_seguro((string)$_POST['item_key'], 'item_regenerar') : '';
        try {
            $motor = $this->pmu_uploads();
            // Spec 035 (D5): el arbol es por CLIENTE. La consola no manda el
            // cliente en el POST, asi que se resuelve del pedido.
            $order = function_exists('wc_get_order') ? wc_get_order($order_id) : null;
            $cliente = ($order && method_exists($order, 'get_customer_id'))
                ? (string)(int)$order->get_customer_id() : '';
            if ($order_id < 1 || $item === '' || !$motor->clave_valida($cliente)) {
                throw new \RuntimeException('motor:regenerar:item:ausente');
            }
            $dir = $motor->dir_order($cliente, $order_id) . DIRECTORY_SEPARATOR . $item;
            if (!is_dir($dir)) {
                throw new \RuntimeException('motor:regenerar:item:ausente');
            }
            foreach ((array)glob($dir . DIRECTORY_SEPARATOR . '*_procesado.pdf') as $previo) {
                @unlink($previo);
            }
            $this->item_generar_pdfs($cliente, $order_id, $item);
        } catch (\Throwable $e) {
            $this->responder(false, [], $e->getMessage());
        }
        $this->responder(true);
    }

    /* ==================== Pestana "Test": smoke nativo ==================== */

    /**
     * Smoke test en vivo: HTTP admin-post, nonce + capability, corre
     * `smoke_checks()` con WordPress/Woo reales y devuelve JSON.
     * No usa exec: es codigo del plugin, apto para hosting compartido.
     */
    public function handle_smoke_test()
    {
        $this->seguridad('personalizador_pdf_smoke');
        $checks = $this->smoke_checks();
        $fallas = [];
        foreach ($checks as $c) {
            if (empty($c['ok'])) {
                $fallas[] = $c['nombre'];
            }
        }
        update_option('personalizador_pdf_smoke_ultimo', [
            'version' => PERSONALIZADOR_PDF_VERSION,
            'fecha' => current_time('mysql'),
            'fallas' => count($fallas),
            'total' => count($checks),
        ], false);
        $this->responder(true, [
            'checks' => $checks,
            'fallas' => $fallas,
            'version' => PERSONALIZADOR_PDF_VERSION,
        ]);
    }

    /**
     * Prueba minima del tunel temporal. No guarda la URL ni envia datos del cliente.
     * Solo acepta Quick Tunnels de Cloudflare para no convertir este check admin en SSRF.
     */
    public function handle_conexion_pc()
    {
        $this->seguridad('personalizador_pdf_conexion_pc');
        $config = $this->ia_config();
        if ($config['token'] === '') {
            $this->responder(false, [], 'Guarda primero el token secreto del servicio IA.');
        }
        $url = $config['url'] . '/health';
        $respuesta = wp_remote_get($url, [
            'timeout' => 8,
            'redirection' => 0,
            'headers' => [
                'Accept' => 'application/json',
                'X-PMU-Token' => $config['token'],
            ],
            'user-agent' => 'Personalizador-PDF/health-check',
        ]);
        if (is_wp_error($respuesta)) {
            $this->responder(false, [], 'No se pudo conectar con la PC: ' . $respuesta->get_error_message());
        }

        $codigo = (int)wp_remote_retrieve_response_code($respuesta);
        $datos = json_decode((string)wp_remote_retrieve_body($respuesta), true);
        if ($codigo !== 200 || !is_array($datos) || ($datos['ok'] ?? false) !== true) {
            $this->responder(false, [], 'La PC no devolvio la respuesta esperada (HTTP ' . $codigo . ').');
        }
        $this->responder(true, ['detalle' => 'Conexion OK: Hostinger recibio respuesta de la PC.']);
    }

    /**
     * Guarda la configuracion del servicio IA. El token solo se acepta por
     * POST autenticado y nunca se devuelve al navegador al leer la configuracion.
     */
    public function handle_ia_config_guardar()
    {
        $this->seguridad('personalizador_pdf_ia_config');
        $urlEntrada = isset($_POST['url']) ? (string)wp_unslash($_POST['url']) : '';
        $base = $this->base_tunel_ia($urlEntrada);
        if ($base === '') {
            $this->responder(false, [], 'Usa https://ai.loc.ar o una URL HTTPS de Quick Tunnel de Cloudflare.');
        }
        $actual = $this->ia_config();
        $token = isset($_POST['token']) ? trim((string)wp_unslash($_POST['token'])) : '';
        $borrar = !empty($_POST['borrar_token']);
        if ($token !== '' && !preg_match('/\A[A-Za-z0-9._~-]{32,256}\z/', $token)) {
            $this->responder(false, [], 'El token debe tener entre 32 y 256 caracteres seguros (letras, numeros, punto, guion o guion bajo).');
        }
        if ($token === '') {
            $token = $borrar ? '' : $actual['token'];
        }
        update_option('personalizador_pdf_ia_config', [
            'url' => $base,
            'token' => $token,
        ], false);
        $this->responder(true, [
            'url' => $base,
            'token_configurado' => $token !== '',
            'detalle' => 'Configuracion guardada. El token no se vuelve a mostrar.',
        ]);
    }

    /** Configuracion persistente del puente IA; el secreto nunca se expone al HTML/JS. */
    private function ia_config()
    {
        $guardada = get_option('personalizador_pdf_ia_config', []);
        $guardada = is_array($guardada) ? $guardada : [];
        $url = $this->base_tunel_ia((string)($guardada['url'] ?? ''));
        $token = (string)($guardada['token'] ?? '');
        if (!preg_match('/\A[A-Za-z0-9._~-]{32,256}\z/', $token)) {
            $token = '';
        }
        return [
            'url' => $url !== '' ? $url : 'https://ai.loc.ar',
            'token' => $token,
        ];
    }

    /** URL permitida para evitar SSRF: hostnames oficiales o Quick Tunnel de Cloudflare. */
    private function base_tunel_ia($entrada)
    {
        $partes = parse_url(trim((string)$entrada));
        $host = is_array($partes) ? strtolower((string)($partes['host'] ?? '')) : '';
        $ruta = is_array($partes) ? (string)($partes['path'] ?? '') : '';
        $esPermitido = $host === 'ai.loc.ar'
            || ($host !== '' && (bool)preg_match('/\A[a-z0-9-]+\.trycloudflare\.com\z/', $host));
        if (!is_array($partes) || strtolower((string)($partes['scheme'] ?? '')) !== 'https' || !$esPermitido
            || isset($partes['user']) || isset($partes['pass']) || isset($partes['port'])
            || isset($partes['query']) || isset($partes['fragment'])
            || ($ruta !== '' && $ruta !== '/')) {
            return '';
        }
        return 'https://' . $host;
    }

    /** Valida la cadena de tareas antes de reenviarla al servicio local. */
    private function validar_pipeline_pc($entrada)
    {
        if ($entrada === '' || strlen($entrada) > 8192) {
            $this->responder(false, [], 'La configuracion de la cadena esta vacia o supera 8 KB.');
        }
        $configuracion = json_decode($entrada, true);
        $formato_opciones = is_array($configuracion)
            && !array_key_exists('tareas', $configuracion)
            && !array_key_exists('predeterminados', $configuracion)
            && !array_diff(array_keys($configuracion), ['escalado', 'quitar_fondo']);
        if ($formato_opciones) {
            $anidada = $configuracion;
            $escalado = $anidada['escalado'] ?? [];
            if (!is_array($escalado)
                || array_diff(array_keys($escalado), ['modo', 'ancho', 'alto', 'alfa'])) {
                $this->responder(false, [], 'escalado contiene opciones desconocidas o no es un objeto.');
            }
            $configuracion = $escalado;
            if (array_key_exists('quitar_fondo', $anidada)) {
                $configuracion['quitar_fondo'] = $anidada['quitar_fondo'];
            }
            $configuracion['tareas'] = [
                ['tipo' => 'quitar_fondo'],
                ['tipo' => 'mejorar'],
            ];
            $entrada_normalizada = wp_json_encode($configuracion);
            if (!is_string($entrada_normalizada)) {
                $this->responder(false, [], 'No se pudo preparar la configuracion anidada.');
            }
            $this->validar_pipeline_pc($entrada_normalizada);
            $salida_opciones = wp_json_encode($anidada);
            if (!is_string($salida_opciones)) {
                $this->responder(false, [], 'No se pudo preparar la configuracion anidada.');
            }
            return $salida_opciones;
        }
        $claves_raiz = ['modo', 'tareas', 'predeterminados', 'ancho', 'alto', 'alfa', 'quitar_fondo'];
        if (!is_array($configuracion) || array_diff(array_keys($configuracion), $claves_raiz)) {
            $this->responder(false, [], 'La configuracion de la cadena contiene opciones desconocidas.');
        }
        if (array_key_exists('modo', $configuracion) && !is_string($configuracion['modo'])) {
            $this->responder(false, [], 'modo debe ser una cadena.');
        }
        $modo_entrada = sanitize_key((string)($configuracion['modo'] ?? ''));
        $formato_nuevo = array_intersect(
            array_keys($configuracion),
            ['ancho', 'alto', 'alfa', 'quitar_fondo']
        ) !== [] || in_array($modo_entrada, ['foto', 'ilustracion'], true);
        if (!in_array($modo_entrada, ['', 'manual', 'automatico', 'foto', 'ilustracion'], true)) {
            $this->responder(false, [], 'El modo debe ser automatico, foto o ilustracion.');
        }
        $modo = $modo_entrada === 'automatico' ? 'automatico' : 'manual';
        $tareas = $configuracion['tareas'] ?? null;
        if (!in_array($modo, ['manual', 'automatico'], true)
            || !is_array($tareas) || count($tareas) < 1 || count($tareas) > 8
            || array_keys($tareas) !== range(0, count($tareas) - 1)) {
            $this->responder(false, [], 'El modo debe ser manual o automatico y la cadena debe tener entre 1 y 8 tareas.');
        }

        $modelos_rembg = [
            'isnet-general-use', 'isnet-anime', 'birefnet-general',
            'birefnet-general-lite', 'birefnet-portrait', 'u2net', 'u2netp', 'silueta',
        ];
        $predeterminados = (array)($configuracion['predeterminados'] ?? []);
        if (array_key_exists('modo', $configuracion) && in_array($modo_entrada, ['automatico', 'foto', 'ilustracion'], true)
            && !array_key_exists('modelo', $predeterminados)) {
            $predeterminados['modelo'] = [
                'automatico' => 'automatico',
                'foto' => 'foto',
                'ilustracion' => 'anime',
            ][$modo_entrada];
        }
        if (array_key_exists('alfa', $configuracion)) {
            $predeterminados['alfa'] = $configuracion['alfa'];
        }
        if (array_key_exists('ancho', $configuracion) || array_key_exists('alto', $configuracion)) {
            foreach (['ancho', 'alto'] as $clave_dimension) {
                if (array_key_exists($clave_dimension, $configuracion)) {
                    $predeterminados[$clave_dimension] = $configuracion[$clave_dimension];
                }
            }
        }
        if (array_key_exists('quitar_fondo', $configuracion)) {
            $opciones_fondo = $configuracion['quitar_fondo'];
            $claves_fondo = [
                'motor', 'modelo', 'post_process_mask', 'alpha_matting',
                'alpha_matting_foreground_threshold', 'alpha_matting_background_threshold',
                'alpha_matting_erode_size',
            ];
            if (!is_array($opciones_fondo) || array_diff(array_keys($opciones_fondo), $claves_fondo)) {
                $this->responder(false, [], 'quitar_fondo debe ser un objeto con opciones conocidas.');
            }
            foreach (['motor', 'modelo'] as $clave_fondo_texto) {
                if (isset($opciones_fondo[$clave_fondo_texto]) && !is_string($opciones_fondo[$clave_fondo_texto])) {
                    $this->responder(false, [], 'quitar_fondo.' . $clave_fondo_texto . ' debe ser una cadena.');
                }
            }
            if (isset($opciones_fondo['motor'])) {
                $predeterminados['motor_fondo'] = $opciones_fondo['motor'];
            }
            if (isset($opciones_fondo['modelo'])) {
                $motor_fondo = $opciones_fondo['motor'] ?? $predeterminados['motor_fondo'] ?? 'birefnet';
                if (!isset($opciones_fondo['motor']) && in_array($opciones_fondo['modelo'], $modelos_rembg, true)) {
                    $motor_fondo = 'rembg';
                }
                $predeterminados[$motor_fondo === 'rembg' ? 'modelo_rembg' : 'modelo_birefnet'] = $opciones_fondo['modelo'];
            }
            foreach ([
                'post_process_mask',
                'alpha_matting',
                'alpha_matting_foreground_threshold',
                'alpha_matting_background_threshold',
                'alpha_matting_erode_size',
            ] as $clave_fondo) {
                if (array_key_exists($clave_fondo, $opciones_fondo)) {
                    $predeterminados[$clave_fondo] = $opciones_fondo[$clave_fondo];
                }
            }
        }
        $tiene_predeterminados = array_key_exists('predeterminados', $configuracion)
            || $formato_nuevo;
        $claves_predeterminadas = [
            'modelo', 'motor_fondo', 'modelo_rembg', 'post_process_mask', 'alpha_matting',
            'alpha_matting_foreground_threshold', 'alpha_matting_background_threshold',
            'alpha_matting_erode_size', 'alfa', 'modelo_birefnet', 'ancho', 'alto',
        ];
        if (array_diff(array_keys($predeterminados), $claves_predeterminadas)) {
            $this->responder(false, [], 'Los predeterminados contienen opciones desconocidas.');
        }
        foreach (['modelo', 'motor_fondo', 'modelo_rembg', 'modelo_birefnet', 'alfa'] as $clave_texto) {
            if (isset($predeterminados[$clave_texto]) && !is_string($predeterminados[$clave_texto])) {
                $this->responder(false, [], 'El predeterminado ' . $clave_texto . ' debe ser una cadena.');
            }
        }
        $modelo_predeterminado = sanitize_key((string)($predeterminados['modelo'] ?? 'automatico'));
        if (!in_array($modelo_predeterminado, ['automatico', 'foto', 'anime'], true)) {
            $this->responder(false, [], 'El modelo predeterminado debe ser automatico, foto o anime.');
        }
        $motor_predeterminado = sanitize_key((string)($predeterminados['motor_fondo'] ?? 'birefnet'));
        if (!in_array($motor_predeterminado, ['birefnet', 'rembg'], true)) {
            $this->responder(false, [], 'El motor predeterminado debe ser birefnet o rembg.');
        }
        $modelo_rembg_predeterminado = sanitize_key((string)($predeterminados['modelo_rembg'] ?? 'isnet-general-use'));
        if (!in_array($modelo_rembg_predeterminado, $modelos_rembg, true)) {
            $this->responder(false, [], 'El modelo rembg predeterminado no es valido.');
        }
        $modelo_birefnet_predeterminado = sanitize_key((string)($predeterminados['modelo_birefnet'] ?? 'birefnet-lite-2k'));
        if ($modelo_birefnet_predeterminado !== 'birefnet-lite-2k') {
            $this->responder(false, [], 'El modelo BiRefNet predeterminado no es valido.');
        }
        if (isset($predeterminados['alfa']) && !is_string($predeterminados['alfa'])) {
            $this->responder(false, [], 'alfa debe ser una cadena.');
        }
        $alfa_predeterminado = sanitize_key((string)($predeterminados['alfa'] ?? 'lanczos'));
        if (!in_array($alfa_predeterminado, ['lanczos', 'anime'], true)) {
            $this->responder(false, [], 'El tratamiento predeterminado del alfa debe ser lanczos o anime.');
        }
        $predeterminados_normalizados = [
            'modelo' => $modelo_predeterminado,
            'motor_fondo' => $motor_predeterminado,
            'modelo_rembg' => $modelo_rembg_predeterminado,
            'modelo_birefnet' => $modelo_birefnet_predeterminado,
            'alfa' => $alfa_predeterminado,
        ];
        foreach (['post_process_mask', 'alpha_matting'] as $clave_booleana) {
            $valor_booleano = $predeterminados[$clave_booleana] ?? false;
            if (!is_bool($valor_booleano)) {
                $this->responder(false, [], $clave_booleana . ' debe ser booleano.');
            }
            $predeterminados_normalizados[$clave_booleana] = $valor_booleano;
        }
        $umbrales_predeterminados = [
            'alpha_matting_foreground_threshold' => [240, 1, 255],
            'alpha_matting_background_threshold' => [10, 0, 254],
            'alpha_matting_erode_size' => [10, 1, 100],
        ];
        foreach ($umbrales_predeterminados as $clave_umbral => $rango) {
            $valor_umbral = $predeterminados[$clave_umbral] ?? $rango[0];
            if (!is_int($valor_umbral) || $valor_umbral < $rango[1] || $valor_umbral > $rango[2]) {
                $this->responder(false, [], $clave_umbral . ' esta fuera de rango.');
            }
            $predeterminados_normalizados[$clave_umbral] = $valor_umbral;
        }
        foreach (['ancho', 'alto'] as $clave_dimension) {
            if (!array_key_exists($clave_dimension, $predeterminados)) {
                continue;
            }
            $valor_dimension = $predeterminados[$clave_dimension];
            if (!is_int($valor_dimension) || $valor_dimension < 0 || $valor_dimension > 3000) {
                $this->responder(false, [], $clave_dimension . ' debe ser un entero de 0 a 3000 px.');
            }
            $predeterminados_normalizados[$clave_dimension] = $valor_dimension;
        }
        if ($predeterminados_normalizados['alpha_matting_background_threshold']
            >= $predeterminados_normalizados['alpha_matting_foreground_threshold']) {
            $this->responder(false, [], 'El umbral de fondo debe ser menor que el umbral de primer plano.');
        }

        $normalizadas = [];
        foreach ($tareas as $tarea) {
            if (!is_array($tarea)) {
                $this->responder(false, [], 'Cada tarea de la cadena debe ser un objeto.');
            }
            if (!isset($tarea['tipo']) || !is_string($tarea['tipo'])) {
                $this->responder(false, [], 'Cada tarea requiere un tipo de tarea como cadena.');
            }
            // responder() es @return never: este punto solo se alcanza con 'tipo' string.
            $tipo = sanitize_key((string)$tarea['tipo']);
            $claves = [
                'detectar' => ['tipo'],
                'mejorar' => ['tipo', 'modelo', 'ancho', 'alto', 'alfa', 'si_categoria'],
                'rellenar_huecos' => ['tipo', 'motor'],
                'quitar_fondo' => [
                    'tipo', 'motor', 'modelo', 'post_process_mask', 'alpha_matting',
                    'alpha_matting_foreground_threshold', 'alpha_matting_background_threshold',
                    'alpha_matting_erode_size', 'si_categoria',
                ],
            ];
            if (!isset($claves[$tipo]) || array_diff(array_keys($tarea), $claves[$tipo])) {
                $this->responder(false, [], 'La cadena contiene un tipo de tarea u opcion desconocidos.');
            }
            foreach (['modelo', 'motor', 'alfa', 'si_categoria'] as $clave_texto) {
                if (isset($tarea[$clave_texto]) && !is_string($tarea[$clave_texto])) {
                    $this->responder(false, [], $clave_texto . ' debe ser una cadena.');
                }
            }
            $fila = ['tipo' => $tipo];
            if ($tipo === 'rellenar_huecos') {
                $motor = isset($tarea['motor'])
                    ? sanitize_key((string)$tarea['motor'])
                    : 'lama';
                if (!in_array($motor, [
                    'lama', 'mat', 'moebius', 'fooocus', 'brushnet', 'powerpaint', 'flux',
                ], true)) {
                    $this->responder(false, [], 'El motor de inpainting no es valido.');
                }
                $fila['motor'] = $motor;
            }
            if ($tipo === 'quitar_fondo') {
                $motor = null;
                if (isset($tarea['motor']) || $tiene_predeterminados) {
                    $motor = sanitize_key((string)($tarea['motor'] ?? $motor_predeterminado));
                    if (!in_array($motor, ['birefnet', 'rembg'], true)) {
                        $this->responder(false, [], 'El motor para quitar el fondo debe ser birefnet o rembg.');
                    }
                    $fila['motor'] = $motor;
                }
                if ($motor === 'rembg') {
                    if (isset($tarea['modelo']) || $tiene_predeterminados) {
                        $modelo = sanitize_key((string)($tarea['modelo'] ?? $modelo_rembg_predeterminado));
                        if (!in_array($modelo, $modelos_rembg, true)) {
                            $this->responder(false, [], 'El modelo rembg no es valido.');
                        }
                        $fila['modelo'] = $modelo;
                    }
                    foreach (['post_process_mask', 'alpha_matting'] as $clave_booleana) {
                        if (!array_key_exists($clave_booleana, $tarea) && !$tiene_predeterminados) {
                            continue;
                        }
                        $valor_booleano = $tarea[$clave_booleana] ?? $predeterminados_normalizados[$clave_booleana];
                        if (!is_bool($valor_booleano)) {
                            $this->responder(false, [], $clave_booleana . ' debe ser booleano.');
                        }
                        $fila[$clave_booleana] = $valor_booleano;
                    }
                    $umbrales = [
                        'alpha_matting_foreground_threshold' => [$predeterminados_normalizados['alpha_matting_foreground_threshold'], 1, 255],
                        'alpha_matting_background_threshold' => [$predeterminados_normalizados['alpha_matting_background_threshold'], 0, 254],
                        'alpha_matting_erode_size' => [$predeterminados_normalizados['alpha_matting_erode_size'], 1, 100],
                    ];
                    foreach ($umbrales as $clave_umbral => $rango) {
                        if (!array_key_exists($clave_umbral, $tarea) && !$tiene_predeterminados) {
                            continue;
                        }
                        $valor_umbral = $tarea[$clave_umbral] ?? $rango[0];
                        if (!is_int($valor_umbral) || $valor_umbral < $rango[1] || $valor_umbral > $rango[2]) {
                            $this->responder(false, [], $clave_umbral . ' esta fuera de rango.');
                        }
                        $fila[$clave_umbral] = $valor_umbral;
                    }
                    $umbral_fondo = $fila['alpha_matting_background_threshold']
                        ?? ($tiene_predeterminados ? $predeterminados_normalizados['alpha_matting_background_threshold'] : null);
                    $umbral_frente = $fila['alpha_matting_foreground_threshold']
                        ?? ($tiene_predeterminados ? $predeterminados_normalizados['alpha_matting_foreground_threshold'] : null);
                    if ($umbral_fondo !== null && $umbral_frente !== null && $umbral_fondo >= $umbral_frente) {
                        $this->responder(false, [], 'El umbral de fondo debe ser menor que el umbral de primer plano.');
                    }
                }
            }
            if ($tipo === 'mejorar') {
                if (isset($tarea['modelo']) || $tiene_predeterminados) {
                    $modelo = sanitize_key((string)($tarea['modelo'] ?? $modelo_predeterminado));
                    if (!in_array($modelo, ['foto', 'anime', 'automatico'], true)) {
                        $this->responder(false, [], 'El modelo de mejora debe ser foto, anime o automatico.');
                    }
                    $fila['modelo'] = $modelo;
                }
                if (isset($tarea['alfa']) || $tiene_predeterminados) {
                    $alfa = sanitize_key((string)($tarea['alfa'] ?? $alfa_predeterminado));
                    if (!in_array($alfa, ['lanczos', 'anime'], true)) {
                        $this->responder(false, [], 'El tratamiento del alfa debe ser lanczos o anime.');
                    }
                    $fila['alfa'] = $alfa;
                }
                if (isset($tarea['ancho']) !== isset($tarea['alto'])) {
                    $this->responder(false, [], 'La mejora requiere ancho y alto juntos.');
                }
                if (isset($tarea['ancho'])) {
                    $ancho = $tarea['ancho'];
                    $alto = $tarea['alto'];
                    if (!is_int($ancho) || !is_int($alto)
                        || $ancho < 0 || $alto < 0 || $ancho > 3000 || $alto > 3000) {
                        $this->responder(false, [], 'Las dimensiones de mejora deben ser enteros de 0 a 3000 px.');
                    }
                    $fila['ancho'] = $ancho;
                    $fila['alto'] = $alto;
                } elseif (isset($predeterminados_normalizados['ancho'], $predeterminados_normalizados['alto'])) {
                    $fila['ancho'] = $predeterminados_normalizados['ancho'];
                    $fila['alto'] = $predeterminados_normalizados['alto'];
                }
            }
            if (isset($tarea['si_categoria'])) {
                $categoria = sanitize_key((string)$tarea['si_categoria']);
                if (!in_array($categoria, ['fotografia', 'grafica'], true)) {
                    $this->responder(false, [], 'si_categoria debe ser fotografia o grafica.');
                }
                $fila['si_categoria'] = $categoria;
            }
            $normalizadas[] = $fila;
        }

        if ($formato_nuevo) {
            $salida_configuracion = $configuracion;
            if ($modo_entrada === '') {
                unset($salida_configuracion['modo']);
            }
            $salida = wp_json_encode($salida_configuracion);
            if (!is_string($salida)) {
                $this->responder(false, [], 'No se pudo preparar la configuracion de la cadena.');
            }
            return $salida;
        }
        $salida_configuracion = ['tareas' => $normalizadas];
        if ($modo_entrada !== '') {
            $salida_configuracion['modo'] = $modo;
        }
        if ($tiene_predeterminados) {
            $salida_configuracion['predeterminados'] = $predeterminados_normalizados;
        }
        $salida = wp_json_encode($salida_configuracion);
        if (!is_string($salida)) {
            $this->responder(false, [], 'No se pudo preparar la configuracion de la cadena.');
        }
        return $salida;
    }

    /** Resume las tareas informadas por el servicio sin exponer datos arbitrarios. */
    private function detalle_pipeline_pc($resultado, $ancho, $alto)
    {
        $partes = [];
        foreach ((array)($resultado['tareas'] ?? []) as $tarea) {
            if (!is_array($tarea)) {
                continue;
            }
            $tipo = sanitize_key((string)($tarea['tipo'] ?? ''));
            $estado = sanitize_key((string)($tarea['estado'] ?? ''));
            if ($tipo === 'detectar') {
                $categoria = sanitize_key((string)($tarea['categoria'] ?? ''));
                if (in_array($categoria, ['fotografia', 'grafica'], true)) {
                    $partes[] = 'Detectado: ' . ($categoria === 'fotografia' ? 'fotografia' : 'grafica')
                        . (!empty($tarea['ambiguo']) ? ' (ambiguo)' : '');
                }
            } elseif ($tipo === 'rellenar_huecos') {
                if ($estado === 'rechazada') {
                    $partes[] = 'Relleno inpainting rechazado; se conserva la imagen original';
                } elseif ($estado === 'omitida') {
                    $partes[] = 'Relleno inpainting omitido';
                } else {
                    $modelo = (string)($tarea['modelo'] ?? '');
                    $partes[] = 'Relleno inpainting aplicado'
                        . ($modelo !== '' ? ' (' . $modelo . ')' : '');
                }
            } elseif (in_array($tipo, ['mejorar', 'quitar_fondo'], true)) {
                $nombre = $tipo === 'mejorar' ? 'Mejora' : 'Eliminacion de fondo';
                if ($tipo === 'quitar_fondo') {
                    $motor = sanitize_key((string)($tarea['motor'] ?? ''));
                    if ($motor === 'birefnet') {
                        $partes[] = 'Motor de fondo: BiRefNet Lite-2K';
                    } elseif ($motor === 'rembg') {
                        $partes[] = 'Motor de fondo: rembg';
                        $modelos_rembg = [
                            'isnet-general-use' => 'IS-Net General',
                            'isnet-anime' => 'IS-Net Anime',
                            'birefnet-general' => 'BiRefNet General',
                            'birefnet-general-lite' => 'BiRefNet General Lite',
                            'birefnet-portrait' => 'BiRefNet Portrait',
                            'u2net' => 'U2-Net',
                            'u2netp' => 'U2-Net pequeno',
                            'silueta' => 'Silueta',
                        ];
                        $modelo_rembg = sanitize_key((string)($tarea['modelo'] ?? ''));
                        if (isset($modelos_rembg[$modelo_rembg])) {
                            $partes[] = 'Modelo rembg: ' . $modelos_rembg[$modelo_rembg];
                        }
                        if (!empty($tarea['post_process_mask'])) {
                            $partes[] = 'Postproceso de mascara';
                        }
                        if (!empty($tarea['alpha_matting'])) {
                            $partes[] = 'Alpha matting';
                        }
                    }
                    $cobertura = $tarea['cobertura_opaca'] ?? null;
                    if (is_numeric($cobertura) && (float)$cobertura >= 0 && (float)$cobertura <= 1) {
                        $partes[] = 'Cobertura: ' . number_format((float)$cobertura * 100, 1, ',', '.') . '%';
                    }
                }
                if ($estado === 'omitida') {
                    $partes[] = $nombre . ' omitida';
                } elseif ($estado === 'rechazada') {
                    $partes[] = $nombre . ' rechazada; se conserva la imagen original';
                } else {
                    $partes[] = $nombre . ' aplicada';
                }
            }
            if (!empty($tarea['advertencia'])) {
                $partes[] = sanitize_text_field((string)$tarea['advertencia']);
            }
            if ($tipo === 'mejorar' && $estado === 'aplicada') {
                $alfa = sanitize_key((string)($tarea['alfa'] ?? ''));
                if (in_array($alfa, ['anime', 'lanczos'], true)) {
                    $partes[] = 'Alfa: ' . ucfirst($alfa);
                } elseif ($alfa === 'sin_transparencia') {
                    $partes[] = 'Alfa: imagen opaca';
                }
            }
        }
        if (isset($resultado['duracion_ms']) && is_numeric($resultado['duracion_ms'])
            && (float)$resultado['duracion_ms'] >= 0) {
            $segundos = (int)round((float)$resultado['duracion_ms'] / 1000);
            $tiempo = sprintf(
                '%02d:%02d:%02d',
                intdiv($segundos, 3600),
                intdiv($segundos % 3600, 60),
                $segundos % 60
            );
            $partes[] = 'Tiempo IA: ' . $tiempo;
        }
        return 'Cadena completada' . ($partes ? ': ' . implode('; ', $partes) : '')
            . '. Salida: ' . $ancho . ' x ' . $alto . ' px.';
    }

    private function codificar_webp_pc($bytes)
    {
        if (!function_exists('imagecreatefromstring') || !function_exists('imagewebp')) {
            throw new RuntimeException('El hosting requiere GD con soporte WebP para comunicarse con el servicio IA.');
        }
        $imagen = @imagecreatefromstring($bytes);
        if (!$imagen) {
            throw new RuntimeException('No se pudo decodificar la imagen para convertirla a WebP.');
        }
        imagealphablending($imagen, false);
        imagesavealpha($imagen, true);
        ob_start();
        $codificada = imagewebp($imagen, null, 92);
        $webp = (string)ob_get_clean();
        unset($imagen);
        if (!$codificada || substr($webp, 0, 4) !== 'RIFF' || substr($webp, 8, 4) !== 'WEBP') {
            throw new RuntimeException('GD no pudo generar una imagen WebP valida.');
        }
        return $webp;
    }

    /** Pruebas admin-post del servicio local: imagen temporal, sin persistir datos. */
    private function preparar_entrada_ia_pc(): array
    {
        $config = $this->ia_config();
        $base = $config['url'];
        $esPipeline = array_key_exists('pipeline', $_POST);
        $pipeline = $esPipeline
            ? $this->validar_pipeline_pc((string)wp_unslash($_POST['pipeline']))
            : '';
        $documentoPipeline = $esPipeline ? json_decode($pipeline, true) : [];
        $tiposPipeline = array_values(array_map(
            static function ($tarea) {
                return is_array($tarea) ? (string)($tarea['tipo'] ?? '') : '';
            },
            (array)($documentoPipeline['tareas'] ?? [])
        ));
        $esInpainting = in_array('rellenar_huecos', $tiposPipeline, true);
        if ($esInpainting && $tiposPipeline !== ['rellenar_huecos']) {
            $this->responder(false, [], 'El relleno de huecos debe probarse como una tarea aislada.');
        }
        $ancho = isset($_POST['ancho']) ? (int)$_POST['ancho'] : 0;
        $alto = isset($_POST['alto']) ? (int)$_POST['alto'] : 0;
        $modo = isset($_POST['modo']) ? sanitize_key((string)wp_unslash($_POST['modo'])) : '';
        $archivo = $_FILES['imagen'] ?? null;
        if ($config['token'] === '' || (!$esPipeline && ($ancho < 1 || $alto < 1 || $ancho > 3000 || $alto > 3000
            || !in_array($modo, ['foto', 'anime'], true)))) {
            $this->responder(false, [], 'Falta configurar el token o el modo/dimensiones son invalidos (cada lado debe ser 1..3000 px).');
        }
        $temporal = is_array($archivo) ? (string)($archivo['tmp_name'] ?? '') : '';
        $esSubida = $temporal !== '' && (is_uploaded_file($temporal) || (PHP_SAPI === 'cli' && is_file($temporal)));
        if (!is_array($archivo) || (int)($archivo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !$esSubida) {
            $this->responder(false, [], 'Elegí una imagen valida para probar.');
        }
        if ((int)($archivo['size'] ?? 0) < 1 || (int)$archivo['size'] > 10 * 1024 * 1024) {
            $this->responder(false, [], 'La imagen debe pesar entre 1 byte y 10 MB.');
        }
        $info = @getimagesize((string)$archivo['tmp_name']);
        $mime = is_array($info) ? (string)$info['mime'] : '';
        if (!in_array($mime, ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], true)) {
            $this->responder(false, [], 'El archivo debe ser una imagen PNG, JPG, GIF o WebP valida.');
        }
        $anchoEntrada = is_array($info) ? (int)$info[0] : 0;
        $altoEntrada = is_array($info) ? (int)$info[1] : 0;
        if ($anchoEntrada < 1 || $altoEntrada < 1 || $anchoEntrada > 3200 || $altoEntrada > 3200
            || $anchoEntrada * $altoEntrada > 30000000) {
            $this->responder(false, [], 'La imagen debe medir hasta 3200 px por lado y 30 megapixeles.');
        }
        if ($esInpainting && ($anchoEntrada > 3000 || $altoEntrada > 3000
            || $anchoEntrada * $altoEntrada > 9000000)) {
            $this->responder(false, [], 'El lienzo para inpainting debe medir hasta 3000 x 3000 px y 9 megapixeles.');
        }
        $bytes = (string)@file_get_contents((string)$archivo['tmp_name']);
        if ($bytes === '') {
            $this->responder(false, [], 'No se pudo leer la imagen subida.');
        }
        try {
            $bytesWebp = $this->codificar_webp_pc($bytes);
        } catch (RuntimeException $error) {
            $this->responder(false, [], $error->getMessage());
        }

        return [
            'config' => $config,
            'base' => $base,
            'es_pipeline' => $esPipeline,
            'pipeline' => $pipeline,
            'es_inpainting' => $esInpainting,
            'ancho' => $ancho,
            'alto' => $alto,
            'modo' => $modo,
            'ancho_entrada' => $anchoEntrada,
            'alto_entrada' => $altoEntrada,
            'bytes_webp' => $bytesWebp,
        ];
    }

    private function solicitar_estado_ia_pc(string $jobId, bool $cancelar = false): array
    {
        $config = $this->ia_config();
        if ($config['token'] === '') {
            $this->responder(false, [], 'Falta configurar el token del Servicio IA de la PC.');
        }
        $url = $config['url'] . '/jobs/' . rawurlencode($jobId) . ($cancelar ? '/cancel' : '');
        $opciones = [
            'timeout' => 8,
            'redirection' => 0,
            'headers' => [
                'Accept' => 'application/json',
                'X-PMU-Token' => $config['token'],
            ],
            'limit_response_size' => 65536,
        ];
        $respuesta = $cancelar
            ? wp_remote_post($url, $opciones)
            : wp_remote_get($url, $opciones);
        if (is_wp_error($respuesta)) {
            $this->responder(false, [], 'No se pudo consultar la PC: ' . $respuesta->get_error_message());
        }
        $codigo = (int)wp_remote_retrieve_response_code($respuesta);
        $datos = json_decode((string)wp_remote_retrieve_body($respuesta), true);
        if ($codigo === 404) {
            $this->responder(false, [], 'La PC ya no reconoce este trabajo. Puede haberse reiniciado el servicio; inicia otra prueba.');
        }
        if ($codigo !== 200 || !is_array($datos) || empty($datos['ok'])) {
            $detalle = is_array($datos) ? sanitize_text_field((string)($datos['error'] ?? '')) : '';
            $this->responder(false, [], $detalle !== ''
                ? 'La PC no pudo consultar el trabajo: ' . $detalle
                : 'La PC devolvio una respuesta invalida al consultar el trabajo (HTTP ' . $codigo . ').');
        }
        $estados = ['queued', 'running', 'cancelling', 'completed', 'failed', 'cancelled'];
        $estado = (string)($datos['estado'] ?? '');
        if (!hash_equals($jobId, (string)($datos['job_id'] ?? ''))
            || !in_array($estado, $estados, true)) {
            $this->responder(false, [], 'La PC devolvio un estado de trabajo invalido.');
        }
        $numeroOpcional = static function (array $fuente, string $clave, int $minimo, int $maximo): ?int {
            if (!array_key_exists($clave, $fuente) || $fuente[$clave] === null) {
                return null;
            }
            if (!is_numeric($fuente[$clave])) {
                return null;
            }
            $valor = (int)$fuente[$clave];
            return $valor >= $minimo && $valor <= $maximo ? $valor : null;
        };
        $porcentaje = $numeroOpcional($datos, 'porcentaje', 0, 95);
        $eta = $numeroOpcional($datos, 'eta_seg', 0, 86400);
        return [
            'job_id' => $jobId,
            'estado' => $estado,
            'fase' => sanitize_text_field((string)($datos['fase'] ?? '')),
            'posicion' => $numeroOpcional($datos, 'posicion', 1, 100000),
            'transcurrido_seg' => $numeroOpcional($datos, 'transcurrido_seg', 0, 86400),
            'porcentaje' => $porcentaje,
            'eta_seg' => $eta,
            'estimacion_aproximada' => $eta !== null && !empty($datos['estimacion_aproximada']),
            'error' => sanitize_text_field((string)($datos['error'] ?? '')),
        ];
    }

    private function clave_trabajo_ia_pc(string $jobId, ?int $userId = null): string
    {
        $userId = $userId ?? (int)get_current_user_id();
        return 'pmu_ia_trabajo_' . $userId . '_' . $jobId;
    }

    private function contexto_trabajo_ia_pc(string $jobId): array
    {
        $clave = $this->clave_trabajo_ia_pc($jobId);
        $contexto = get_option($clave, false);
        if (!is_array($contexto) || (int)($contexto['_expira'] ?? 0) <= time()) {
            delete_option($clave);
            $this->responder(false, [], 'Este trabajo no pertenece a esta sesion del administrador o ya vencio.');
        }
        unset($contexto['_expira']);
        return $contexto;
    }

    public function expirar_contexto_trabajo_ia_pc($userId, $jobId)
    {
        $userId = (int)$userId;
        $jobId = strtolower((string)$jobId);
        if ($userId < 1 || !preg_match('/\A[a-f0-9]{32}\z/', $jobId)) {
            return;
        }
        $clave = $this->clave_trabajo_ia_pc($jobId, $userId);
        $contexto = get_option($clave, false);
        if (!is_array($contexto) || (int)($contexto['_expira'] ?? 0) <= time()) {
            delete_option($clave);
        }
    }

    public function handle_ia_trabajo_inicio()
    {
        $this->seguridad_ia('personalizador_pdf_ia_trabajo');
        $entrada = $this->preparar_entrada_ia_pc();
        $config = $entrada['config'];
        $headers = [
            'Accept' => 'application/json',
            'Content-Type' => 'image/webp',
            'X-PMU-Token' => $config['token'],
            'X-PMU-Operacion' => $entrada['es_pipeline'] ? 'procesar' : 'redimensionar',
        ];
        if ($entrada['es_pipeline']) {
            $headers['X-PMU-Pipeline'] = $entrada['pipeline'];
        } else {
            $headers['X-PMU-Ancho'] = (string)$entrada['ancho'];
            $headers['X-PMU-Alto'] = (string)$entrada['alto'];
            $headers['X-PMU-Modo'] = $entrada['modo'];
        }
        $respuesta = wp_remote_post($entrada['base'] . '/jobs', [
            'timeout' => 15,
            'redirection' => 0,
            'headers' => $headers,
            'body' => $entrada['bytes_webp'],
            'limit_response_size' => 65536,
        ]);
        if (is_wp_error($respuesta)) {
            $this->responder(false, [], 'No se pudo iniciar el trabajo en la PC: ' . $respuesta->get_error_message());
        }
        $codigo = (int)wp_remote_retrieve_response_code($respuesta);
        $datos = json_decode((string)wp_remote_retrieve_body($respuesta), true);
        if ($codigo !== 202 || !is_array($datos) || empty($datos['ok'])) {
            $detalle = is_array($datos) ? sanitize_text_field((string)($datos['error'] ?? '')) : '';
            $this->responder(false, [], $detalle !== ''
                ? 'La PC rechazo el trabajo: ' . $detalle
                : 'La PC devolvio una respuesta invalida al iniciar el trabajo (HTTP ' . $codigo . ').');
        }
        $jobId = (string)($datos['job_id'] ?? '');
        if (!preg_match('/\A[a-f0-9]{32}\z/', $jobId)) {
            $this->responder(false, [], 'La PC devolvio un identificador de trabajo invalido.');
        }
        $contexto = [
            'es_pipeline' => $entrada['es_pipeline'],
            'pipeline' => $entrada['pipeline'],
            'es_inpainting' => $entrada['es_inpainting'],
            'ancho' => $entrada['ancho'],
            'alto' => $entrada['alto'],
            'modo' => $entrada['modo'],
            'ancho_entrada' => $entrada['ancho_entrada'],
            'alto_entrada' => $entrada['alto_entrada'],
            '_expira' => time() + 1800,
        ];
        if (!add_option($this->clave_trabajo_ia_pc($jobId), $contexto, '', 'no')) {
            $cancelacion = wp_remote_post($entrada['base'] . '/jobs/' . rawurlencode($jobId) . '/cancel', [
                'timeout' => 8,
                'redirection' => 0,
                'headers' => [
                    'Accept' => 'application/json',
                    'X-PMU-Token' => $config['token'],
                ],
                'limit_response_size' => 65536,
            ]);
            $detalle = is_wp_error($cancelacion)
                ? ' No se pudo confirmar su cancelacion: ' . $cancelacion->get_error_message()
                : ((int)wp_remote_retrieve_response_code($cancelacion) !== 200
                    ? ' La PC no confirmo su cancelacion.'
                    : ' La PC confirmo su cancelacion.');
            $this->responder(false, [], 'No se pudo guardar el contexto del trabajo.' . $detalle);
        }
        wp_schedule_single_event(
            (int)$contexto['_expira'],
            'personalizador_pdf_ia_trabajo_expirar',
            [(int)get_current_user_id(), $jobId]
        );
        $this->responder(true, [
            'job_id' => $jobId,
            'estado' => 'queued',
        ]);
    }

    public function handle_ia_trabajo_estado()
    {
        $this->seguridad_ia('personalizador_pdf_ia_trabajo');
        $jobId = strtolower(sanitize_text_field((string)wp_unslash($_POST['job_id'] ?? '')));
        if (!preg_match('/\A[a-f0-9]{32}\z/', $jobId)) {
            $this->responder(false, [], 'El identificador del trabajo no es valido.');
        }
        $this->contexto_trabajo_ia_pc($jobId);
        $estado = $this->solicitar_estado_ia_pc($jobId);
        if (in_array($estado['estado'], ['failed', 'cancelled'], true)) {
            delete_option($this->clave_trabajo_ia_pc($jobId));
        }
        $this->responder(true, $estado);
    }

    public function handle_ia_trabajo_cancelar()
    {
        $this->seguridad_ia('personalizador_pdf_ia_trabajo');
        $jobId = strtolower(sanitize_text_field((string)wp_unslash($_POST['job_id'] ?? '')));
        if (!preg_match('/\A[a-f0-9]{32}\z/', $jobId)) {
            $this->responder(false, [], 'El identificador del trabajo no es valido.');
        }
        $this->contexto_trabajo_ia_pc($jobId);
        $estado = $this->solicitar_estado_ia_pc($jobId, true);
        if (in_array($estado['estado'], ['failed', 'cancelled'], true)) {
            delete_option($this->clave_trabajo_ia_pc($jobId));
        }
        $this->responder(true, $estado);
    }

    private function info_imagen_pc(string $bytes)
    {
        set_error_handler(static function () {
            return true;
        });
        try {
            $info = getimagesizefromstring($bytes);
        } finally {
            restore_error_handler();
        }
        return is_array($info) ? $info : false;
    }

    public function handle_ia_trabajo_resultado()
    {
        $this->seguridad_ia('personalizador_pdf_ia_trabajo');
        $jobId = strtolower(sanitize_text_field((string)wp_unslash($_POST['job_id'] ?? '')));
        if (!preg_match('/\A[a-f0-9]{32}\z/', $jobId)) {
            $this->responder(false, [], 'El identificador del trabajo no es valido.');
        }
        $contexto = $this->contexto_trabajo_ia_pc($jobId);
        $estado = $this->solicitar_estado_ia_pc($jobId);
        if ($estado['estado'] !== 'completed') {
            $this->responder(false, [], 'El trabajo todavia no termino (estado: ' . $estado['estado'] . ').');
        }
        $config = $this->ia_config();
        if ($config['token'] === '') {
            $this->responder(false, [], 'Falta configurar el token del Servicio IA de la PC.');
        }
        $respuesta = wp_remote_get($config['url'] . '/jobs/' . rawurlencode($jobId) . '/result', [
            'timeout' => 30,
            'redirection' => 0,
            'headers' => [
                'Accept' => 'image/webp',
                'X-PMU-Token' => $config['token'],
            ],
            'limit_response_size' => 16 * 1024 * 1024 + 1,
        ]);
        if (is_wp_error($respuesta)) {
            $this->responder(false, [], 'No se pudo recuperar el resultado desde la PC: ' . $respuesta->get_error_message());
        }
        $codigo = (int)wp_remote_retrieve_response_code($respuesta);
        $salida = (string)wp_remote_retrieve_body($respuesta);
        if ($codigo !== 200) {
            $errorRemoto = json_decode($salida, true);
            $detalle = is_array($errorRemoto)
                ? sanitize_text_field((string)($errorRemoto['error'] ?? ''))
                : '';
            $this->responder(false, [], $detalle !== ''
                ? 'La PC no pudo entregar el resultado: ' . $detalle
                : 'La PC no pudo entregar el resultado (HTTP ' . $codigo . ').');
        }
        if (strlen($salida) > 16 * 1024 * 1024) {
            $this->responder(false, [], 'El WebP devuelto supera el limite de 16 MB para esta prueba.');
        }
        $infoSalida = $salida !== '' ? $this->info_imagen_pc($salida) : false;
        $anchoSalida = is_array($infoSalida) ? (int)$infoSalida[0] : 0;
        $altoSalida = is_array($infoSalida) ? (int)$infoSalida[1] : 0;
        $esWebpSalida = substr($salida, 0, 4) === 'RIFF' && substr($salida, 8, 4) === 'WEBP'
            && is_array($infoSalida) && (string)($infoSalida['mime'] ?? '') === 'image/webp';
        $salidaInvalida = !$esWebpSalida || $anchoSalida < 1 || $altoSalida < 1
            || $anchoSalida > 3000 || $altoSalida > 3000 || $anchoSalida * $altoSalida > 9000000;
        if (!empty($contexto['es_inpainting'])) {
            $salidaInvalida = $salidaInvalida
                || $anchoSalida !== (int)($contexto['ancho_entrada'] ?? 0)
                || $altoSalida !== (int)($contexto['alto_entrada'] ?? 0);
        } elseif (empty($contexto['es_pipeline'])) {
            $salidaInvalida = $salidaInvalida
                || $anchoSalida !== (int)($contexto['ancho'] ?? 0)
                || $altoSalida !== (int)($contexto['alto'] ?? 0);
        }
        if ($salidaInvalida) {
            $this->responder(false, [], !empty($contexto['es_inpainting'])
                ? 'La PC no devolvio un WebP valido del mismo tamaño que el lienzo.'
                : 'La PC no devolvio un WebP valido con las dimensiones permitidas.');
        }
        $nombreSalida = '';
        $detalle = '';
        if (!empty($contexto['es_pipeline'])) {
            $datosPipeline = json_decode((string)wp_remote_retrieve_header($respuesta, 'x-pmu-resultado'), true);
            if (!is_array($datosPipeline) || !isset($datosPipeline['tareas']) || !is_array($datosPipeline['tareas'])) {
                $this->responder(false, [], 'La PC no devolvio los metadatos de la cadena procesada.');
            }
            $nombreSalida = !empty($contexto['es_inpainting'])
                ? 'prueba-pc-inpainting-' . $anchoSalida . 'x' . $altoSalida . '.webp'
                : 'prueba-pc-cadena-' . $anchoSalida . 'x' . $altoSalida . '.webp';
            $detalle = $this->detalle_pipeline_pc($datosPipeline, $anchoSalida, $altoSalida);
        } else {
            $modo = (string)($contexto['modo'] ?? '');
            $nombreModo = $modo === 'foto' ? 'foto' : 'anime';
            $modelo = $modo === 'foto' ? 'realesr-general-x4v3' : 'RealESRGAN_x4plus_anime_6B';
            $nombreSalida = 'prueba-pc-' . $nombreModo . '-' . $anchoSalida . 'x' . $altoSalida . '.webp';
            $detalle = 'Superresolucion ' . $modelo . ' recibida: ' . $anchoSalida . ' x ' . $altoSalida . ' px.';
        }
        delete_option($this->clave_trabajo_ia_pc($jobId));
        $this->responder(true, [
            'imagen_base64' => base64_encode($salida),
            'nombre' => $nombreSalida,
            'detalle' => $detalle,
            'mime' => 'image/webp',
        ]);
    }

    public function handle_redimensionar_pc()
    {
        $this->seguridad('personalizador_pdf_redimensionar_pc');
        $entrada = $this->preparar_entrada_ia_pc();
        $config = $entrada['config'];
        $base = $entrada['base'];
        $esPipeline = $entrada['es_pipeline'];
        $pipeline = $entrada['pipeline'];
        $esInpainting = $entrada['es_inpainting'];
        $ancho = $entrada['ancho'];
        $alto = $entrada['alto'];
        $modo = $entrada['modo'];
        $anchoEntrada = $entrada['ancho_entrada'];
        $altoEntrada = $entrada['alto_entrada'];
        $bytesWebp = $entrada['bytes_webp'];
        $headers = [
            'Accept' => 'image/webp',
            'Content-Type' => 'image/webp',
            'X-PMU-Token' => $config['token'],
        ];
        if ($esPipeline) {
            $headers['X-PMU-Pipeline'] = $pipeline;
        } else {
            $headers['X-PMU-Ancho'] = (string)$ancho;
            $headers['X-PMU-Alto'] = (string)$alto;
            $headers['X-PMU-Modo'] = $modo;
        }
        $respuesta = wp_remote_post($base . ($esPipeline ? '/procesar' : '/redimensionar'), [
            'timeout' => $esPipeline ? 180 : 120,
            'redirection' => 0,
            'headers' => $headers,
            'body' => $bytesWebp,
            'limit_response_size' => 16 * 1024 * 1024,
        ]);
        if (is_wp_error($respuesta)) {
            $this->responder(false, [], 'No se pudo conectar con la PC: ' . $respuesta->get_error_message());
        }
        $codigo = (int)wp_remote_retrieve_response_code($respuesta);
        $salida = (string)wp_remote_retrieve_body($respuesta);
        if ($codigo !== 200) {
            $errorRemoto = json_decode($salida, true);
            $detalle = is_array($errorRemoto) ? sanitize_text_field((string)($errorRemoto['error'] ?? '')) : '';
            if ($codigo === 404 || strpos($detalle, 'solo admite modo, tareas y predeterminados') !== false) {
                $this->responder(false, [], 'El Servicio IA de la PC esta desactualizado. Reinicialo para cargar el soporte del JSON de opciones.');
            }
            $this->responder(false, [], $detalle !== ''
                ? 'La PC no pudo procesar la imagen: ' . $detalle
                : 'La PC no pudo procesar la imagen (HTTP ' . $codigo . ').');
        }
        $infoSalida = $salida !== '' ? $this->info_imagen_pc($salida) : false;
        $anchoSalida = is_array($infoSalida) ? (int)$infoSalida[0] : 0;
        $altoSalida = is_array($infoSalida) ? (int)$infoSalida[1] : 0;
        $esWebpSalida = substr($salida, 0, 4) === 'RIFF' && substr($salida, 8, 4) === 'WEBP'
            && is_array($infoSalida) && (string)($infoSalida['mime'] ?? '') === 'image/webp';
        $salidaInvalida = !is_array($infoSalida) || $anchoSalida < 1 || $altoSalida < 1
            || !$esWebpSalida;
        if ($esInpainting) {
            $salidaInvalida = $salidaInvalida
                || $anchoSalida !== $anchoEntrada || $altoSalida !== $altoEntrada;
        } else {
            $salidaInvalida = $salidaInvalida
                || ($esPipeline && ($anchoSalida > 3000 || $altoSalida > 3000)) // 9 MP como maximo
                || (!$esPipeline && ($anchoSalida !== $ancho || $altoSalida !== $alto));
        }
        if ($salidaInvalida) {
            $this->responder(false, [], $esInpainting
                ? 'La PC no devolvio un WebP valido del mismo tamaño que el lienzo.'
                : 'La PC no devolvio un WebP valido con las dimensiones solicitadas.');
        }
        $limiteSalida = 16 * 1024 * 1024;
        if (strlen($salida) > $limiteSalida) {
            $this->responder(false, [], 'El WebP devuelto supera el limite de 16 MB para esta prueba.');
        }
        if ($esPipeline) {
            $datosPipeline = json_decode((string)wp_remote_retrieve_header($respuesta, 'x-pmu-resultado'), true);
            if (!is_array($datosPipeline) || !isset($datosPipeline['tareas']) || !is_array($datosPipeline['tareas'])) {
                $this->responder(false, [], 'La PC no devolvio los metadatos de la cadena procesada.');
            }
            $nombreSalida = $esInpainting
                ? 'prueba-pc-inpainting-' . $anchoSalida . 'x' . $altoSalida . '.webp'
                : 'prueba-pc-cadena-' . $anchoSalida . 'x' . $altoSalida . '.webp';
            $detalle = $this->detalle_pipeline_pc($datosPipeline, $anchoSalida, $altoSalida);
        } else {
            $nombreModo = $modo === 'foto' ? 'foto' : 'anime';
            $modelo = $modo === 'foto' ? 'realesr-general-x4v3' : 'RealESRGAN_x4plus_anime_6B';
            $nombreSalida = 'prueba-pc-' . $nombreModo . '-' . $ancho . 'x' . $alto . '.webp';
            $detalle = 'Superresolucion ' . $modelo . ' recibida: ' . $ancho . ' x ' . $alto . ' px.';
        }
        $this->responder(true, [
            'imagen_base64' => base64_encode($salida),
            'nombre' => $nombreSalida,
            'detalle' => $detalle,
            'mime' => 'image/webp',
        ]);
    }

    /** Guarda explicitamente las opciones predeterminadas del servicio local. */
    public function handle_guardar_predeterminados_pc()
    {
        $this->seguridad('personalizador_pdf_guardar_predeterminados_pc');
        $config = $this->ia_config();
        if ($config['token'] === '') {
            $this->responder(false, [], 'Configura el token del servicio IA antes de guardar opciones.');
        }
        $entrada = (string)wp_unslash($_POST['pipeline'] ?? '');
        $documento = json_decode($entrada, true);
        if (!is_array($documento)
            || (array_key_exists('escalado', $documento) && !is_array($documento['escalado']))) {
            $this->responder(false, [], 'El JSON de opciones predeterminadas debe ser un objeto valido.');
        }
        if (array_diff(array_keys($documento), ['escalado', 'quitar_fondo'])) {
            $this->responder(false, [], 'Solo se pueden guardar opciones de la pestaña seleccionada.');
        }
        $documento_validar = (array)($documento['escalado'] ?? []);
        if (array_key_exists('quitar_fondo', $documento)) {
            $documento_validar['quitar_fondo'] = $documento['quitar_fondo'];
        }
        $documento_validar['tareas'] = [
            ['tipo' => 'quitar_fondo'],
            ['tipo' => 'mejorar'],
        ];
        $entrada_validar = wp_json_encode($documento_validar);
        if (!is_string($entrada_validar)) {
            $this->responder(false, [], 'No se pudo validar el JSON de opciones predeterminadas.');
        }
        $this->validar_pipeline_pc($entrada_validar);
        $opciones = [];
        if (isset($documento['escalado'])) {
            $opciones['escalado'] = $documento['escalado'];
        }
        if (isset($documento['quitar_fondo'])) {
            $opciones['quitar_fondo'] = $documento['quitar_fondo'];
        }
        if ($opciones === [] || (($opciones['escalado'] ?? []) === [] && !isset($opciones['quitar_fondo']))) {
            $this->responder(false, [], 'El JSON no contiene opciones globales para guardar.');
        }
        $cuerpo = wp_json_encode($opciones);
        if (!is_string($cuerpo)) {
            $this->responder(false, [], 'No se pudieron preparar las opciones predeterminadas.');
        }
        $respuesta = wp_remote_post($config['url'] . '/preferencias', [
            'timeout' => 30,
            'redirection' => 0,
            'headers' => [
                'Accept' => 'application/json',
                'Content-Type' => 'application/json; charset=utf-8',
                'X-PMU-Token' => $config['token'],
            ],
            'body' => $cuerpo,
            'limit_response_size' => 16384,
        ]);
        if (is_wp_error($respuesta)) {
            $this->responder(false, [], 'No se pudieron guardar las opciones en la PC: ' . $respuesta->get_error_message());
        }
        $codigo = (int)wp_remote_retrieve_response_code($respuesta);
        $resultado = json_decode((string)wp_remote_retrieve_body($respuesta), true);
        if ($codigo !== 200 || !is_array($resultado) || ($resultado['ok'] ?? false) !== true) {
            $detalle = is_array($resultado)
                ? sanitize_text_field((string)($resultado['error'] ?? ''))
                : '';
            if ($codigo === 404) {
                $this->responder(false, [], 'El Servicio IA de la PC no reconoce /preferencias. Reinicialo para cargar la version actualizada.');
            }
            $this->responder(false, [], $detalle !== ''
                ? 'La PC rechazo las opciones predeterminadas: ' . $detalle
                : 'La PC no confirmo el guardado de las opciones predeterminadas (HTTP ' . $codigo . ').');
        }
        $this->responder(true, [
            'detalle' => 'Opciones predeterminadas guardadas en la PC.',
            'predeterminados' => (array)($resultado['predeterminados'] ?? []),
        ]);
    }

    /** Ultima corrida del smoke (o null si nunca corrio). */
    public function smoke_ultimo()
    {
        $u = get_option('personalizador_pdf_smoke_ultimo', null);
        return is_array($u) ? $u : null;
    }

    /** true si la version instalada cambio desde la ultima corrida del smoke. */
    public function smoke_pendiente()
    {
        $u = $this->smoke_ultimo();
        return $u === null || (string)($u['version'] ?? '') !== PERSONALIZADOR_PDF_VERSION;
    }

    /** Checks del smoke (entorno + recursos + motor + hooks + consola). */
    public function smoke_checks()
    {
        $out = [];
        $add = function ($nombre, $ok, $detalle = '') use (&$out) {
            $out[] = ['nombre' => $nombre, 'ok' => (bool)$ok, 'detalle' => (string)$detalle];
        };
        $this->smoke_entorno($add);
        $this->smoke_recursos($add);
        $this->smoke_motor($add);
        $this->smoke_hooks($add);
        $this->smoke_woo($add);
        $this->smoke_consola($add);
        // Spec 030 (anti-drift): la biblioteca vive en DOS archivos; si un deploy deja uno
        // viejo, la tira queda vacia EN SILENCIO (paso el 2026-10-23). Esto lo canta.
        // Spec 030 (§6 P2/P4): MEDICION del peso por identidad (solo lectura: informa, no decide).
        $pesoBib = $this->biblioteca_peso_identidades();
        $add('Biblioteca: peso por identidad (medicion P2/P4)', true, $pesoBib['resumen']);
        $this->sesion(); // carga inc/class-pmu-sesion.php (lazy) antes de mirar metodos
        // Spec 039 (anti-drift): la clase cambio con el retiro del modelo "familias".
        // Se verifican los metodos que HOY deben existir: si un deploy deja la version
        // vieja, esto lo canta (y si deja la nueva a medias, tambien).
        $faltanBib = [];
        foreach (['imagenes', 'borrar_original_item', 'ruta_fila_subida_public', 'guardar_subida', 'limpiar_ttl'] as $mBib) {
            if (!method_exists('PMU_Sesion', $mBib)) {
                $faltanBib[] = $mBib;
            }
        }
        // Los helpers del modelo "familias" NO deben existir (si aparecen, el deploy
        // mezclo versiones): `familias`/`familia_de`/`familia_por_sha`/`ruta_familia`.
        $sobranBib = [];
        foreach (['familias', 'familia_de', 'familia_por_sha', 'ruta_familia'] as $mBib) {
            if (method_exists('PMU_Sesion', $mBib)) {
                $sobranBib[] = $mBib;
            }
        }
        $add(
            'Biblioteca: PMU_Sesion al dia (metodos de la spec 039)',
            !$faltanBib && !$sobranBib,
            $faltanBib ? ('FALTA(n): ' . implode(', ', $faltanBib) . ' en inc/class-pmu-sesion.php')
                : ($sobranBib ? ('SOBRA(n) del modelo familias: ' . implode(', ', $sobranBib)) : 'ok')
        );
        return $out;
    }

    /** 1-2: entorno PHP y permisos de escritura. */
    private function smoke_entorno($add)
    {
        $add('PHP >= 7.4', version_compare(PHP_VERSION, '7.4', '>='), PHP_VERSION);
        $add('Extension zlib', extension_loaded('zlib'), extension_loaded('zlib') ? 'presente' : 'falta');
        // Spec 012 (T022b, D14): el cargador de imagenes del comprador depende de
        // GD + WebP. Antes el check solo miraba que GD estuviera presente, asi
        // que un hosting sin WebP se enteraba recien cuando fallaba un pedido.
        $gd = extension_loaded('gd');
        // Spec 035 (T007f): GD con WebP dejo de ser opcional. El compositor de
        // fotos la necesita; sin ella el plugin no puede entregar fotos.
        $add('Extension GD (requisito desde la 035)', $gd,
            $gd ? 'presente' : 'falta: no se pueden componer las fotos del comprador');
        $leeWebp = $gd && function_exists('imagecreatefromwebp');
        $escribeWebp = $gd && function_exists('imagewebp');
        if (!$gd) {
            $add('GD + WebP (cargador de imagenes)', false, 'falta GD: no se pueden leer fotos');
        } elseif (!$leeWebp || !$escribeWebp) {
            $add('GD + WebP (cargador de imagenes)', false,
                'GD sin WebP: el cargador no puede leer ni guardar las fotos del comprador');
        } else {
            $add('GD + WebP (cargador de imagenes)', true,
                'GD ' . (defined('GD_VERSION') ? GD_VERSION : '?') . ': lectura y escritura WebP');
        }
        // Spec 035 (T007f): el COMPOSITOR es lo que arma la foto del pedido.
        $add('Compositor de fotos (engine/Compositor.php)', Compositor::gd(),
            Compositor::gd() ? 'GD + WebP listos' : 'motor:compositor:gd');
        $motor = $this->pmu_uploads();
        foreach (['pdfs', 'img', 'tm-presets', 'tmp', 'orders'] as $ambito) {
            $dir = '';
            $ok = false;
            try {
                $dir = $motor->dir_ambito($ambito, true);
                $ok = is_dir($dir) && wp_is_writable($dir);
            } catch (\Throwable $e) {
                $dir = $e->getMessage();
            }
            $add('Escritura en uploads/pmu/' . $ambito, $ok, $dir);
        }
    }

    /** 3: catalogos de recursos legibles y coherentes. */
    private function smoke_recursos($add)
    {
        $motor = $this->pmu_uploads();
        $catalogos = ['tm-presets' => 'presets.json', 'img' => 'img.json', 'fonts' => 'fonts.json'];
        foreach ($catalogos as $ambito => $archivo) {
            $ok = false;
            $detalle = '';
            try {
                $ruta = $motor->dir_ambito($ambito, true) . DIRECTORY_SEPARATOR . $archivo;
                if (!is_file($ruta)) {
                    $ok = true;
                    $detalle = 'sin catalogo (se crea en la primera alta)';
                } else {
                    $json = json_decode((string)@file_get_contents($ruta), true);
                    $ok = is_array($json) && isset($json['items']);
                    $detalle = $ok ? count((array)$json['items']) . ' items' : 'catalogo ilegible';
                }
            } catch (\Throwable $e) {
                $detalle = $e->getMessage();
            }
            $add('Catalogo ' . $ambito . '/' . $archivo, $ok, $detalle);
        }
    }

    /** 4: deteccion + dataset vigente por PDF (misma validacion que el Motor). */
    private function smoke_motor($add)
    {
        $pdfs = $this->pdfs_subidos();
        $add('PDFs subidos', true, $pdfs ? count($pdfs) . ': ' . implode(', ', array_slice($pdfs, 0, 3)) : 'ninguno todavia');
        $ok = true;
        $detalle = '';
        foreach (array_slice($pdfs, 0, 5) as $archivo) {
            $nombre = $this->nombre_de($archivo);
            try {
                $analisis = $this->analisis_de($nombre);
                if (!$analisis) {
                    $ok = false;
                    $detalle .= $nombre . ': sin analisis; ';
                    continue;
                }
                $bytes = (string)@file_get_contents($this->ruta_pdf($archivo));
                if ($bytes === '') {
                    $ok = false;
                    $detalle .= $nombre . ': PDF ilegible; ';
                    continue;
                }
                $pdf = new \ExtractCorel\Engine\Pdf($bytes);
                $pdf->load();
                $grupos = (new Detector($pdf))->analizarPdf()['grupos'];
                Motor::validarDataset($analisis, $grupos);
                $detalle .= $nombre . ': ' . count($grupos) . ' grupos; ';
            } catch (\Throwable $e) {
                $ok = false;
                $detalle .= $nombre . ': ' . $e->getMessage() . '; ';
            }
        }
        $add('Motor: deteccion y dataset vigentes', $ok, $detalle !== '' ? $detalle : 'sin PDFs que verificar');
        $dir_mod = PERSONALIZADOR_PDF_PATH . 'modules' . DIRECTORY_SEPARATOR . 'textmuy' . DIRECTORY_SEPARATOR;
        $add('TextMuy: editor (index.html)', is_file($dir_mod . 'index.html'));
        $add('TextMuy: render-core.html', is_file($dir_mod . 'render-core.html'));
    }

    /** 5: hooks de la consola registrados (contrato con assets/admin.js). */
    private function smoke_hooks($add)
    {
        $acciones = [
            'subir_pdf', 'reanalizar', 'procesar', 'borrar', 'config',
            'subir_imagen', 'quitar_imagen', 'mockups', 'smoke', 'conexion_pc', 'redimensionar_pc', 'ia_config',
        ];
        $faltan = [];
        foreach ($acciones as $accion) {
            if (!has_action('admin_post_personalizador_pdf_' . $accion)) {
                $faltan[] = $accion;
            }
        }
        $add('Hooks admin-post registrados', !$faltan, $faltan ? 'faltan: ' . implode(', ', $faltan) : count($acciones) . ' hooks');
    }

    /** 7: WooCommerce y asociaciones PDF-producto (si esta activo). */
    private function smoke_woo($add)
    {
        if (!function_exists('wc_get_products')) {
            $add('WooCommerce activo', false, 'no activo: ficha y ciclo de compra no disponibles');
            return;
        }
        $productos = [];
        try {
            $productos = (array)wc_get_products(['status' => 'publish', 'limit' => 5, 'orderby' => 'title', 'order' => 'ASC']);
        } catch (\Throwable $e) {
            $productos = [];
        }
        $add('Woo: wc_get_products responde', is_array($productos), count($productos) . ' productos');
        $rotos = [];
        $asociados = 0;
        foreach ($this->pdfs_subidos() as $archivo) {
            $config = $this->config_de($this->nombre_de($archivo));
            foreach ((array)($config['productos'] ?? []) as $pid) {
                $asociados++;
                if (!wc_get_product((int)$pid)) {
                    $rotos[] = $this->nombre_de($archivo) . '->' . (int)$pid;
                }
            }
        }
        $add('Woo: asociaciones PDF-producto validas', !$rotos, $rotos ? 'rotas: ' . implode(', ', $rotos) : $asociados . ' asociaciones');
    }

    /** 8: la consola renderiza sin fatal (include real del panel). */
    private function smoke_consola($add)
    {
        $ok = true;
        $detalle = '';
        try {
            ob_start();
            $render = function () {
                $seleccionado = '';
                $get = [];
                $post_url = admin_url('admin-post.php');
                include PERSONALIZADOR_PDF_PATH . 'admin/pdfs.php';
            };
            $render = $render->bindTo($this, get_class($this));
            $render();
            $html = (string)ob_get_clean();
            $ok = $html !== '';
            $detalle = strlen($html) . ' bytes de HTML';
        } catch (\Throwable $e) {
            while (ob_get_level() > 0) {
                @ob_end_clean();
            }
            $ok = false;
            $detalle = $e->getMessage();
        }
        $add('Consola: render sin fatal', $ok, $detalle);
        // La pestana Pedidos es un include propio: se renderiza aparte para que
        // un error de despliegue se vea en el smoke (no al navegar a la tab).
        $ok_ped = true;
        $detalle_ped = '';
        try {
            ob_start();
            $render_ped = function () {
                include PERSONALIZADOR_PDF_PATH . 'admin/pedidos.php';
            };
            $render_ped = $render_ped->bindTo($this, get_class($this));
            $render_ped();
            $html_ped = (string)ob_get_clean();
            $ok_ped = $html_ped !== '';
            $detalle_ped = strlen($html_ped) . ' bytes de HTML';
        } catch (\Throwable $e) {
            while (ob_get_level() > 0) {
                @ob_end_clean();
            }
            $ok_ped = false;
            $detalle_ped = $e->getMessage();
        }
        $add('Consola: render pestana Pedidos', $ok_ped, $detalle_ped);
        // Spec 011 (T049): el editor de mockups tiene su nucleo compartido; si
        // el despliegue subio la consola sin esos estaticos, el editor no
        // monta y el admin pierde la herramienta. Se verifica el fichero y el
        // punto de entrada que usa la pagina.
        $ok_mk = true;
        $detalle_mk = '';
        try {
            $nucleo = PERSONALIZADOR_PDF_PATH . 'assets/mockup-render.js';
            $geometria = PERSONALIZADOR_PDF_PATH . 'assets/mockup-geometria.js';
            $editor = PERSONALIZADOR_PDF_PATH . 'assets/mockups.js';
            $faltan = [];
            foreach (['nucleo' => $nucleo, 'geometria' => $geometria, 'editor' => $editor] as $etiqueta => $ruta) {
                if (!is_file($ruta)) {
                    $faltan[] = $etiqueta;
                }
            }
            $ok_mk = $faltan === [];
            $detalle_mk = $faltan === []
                ? 'nucleo + geometria + editor presentes'
                : 'faltan: ' . implode(', ', $faltan);
        } catch (\Throwable $e) {
            $ok_mk = false;
            $detalle_mk = $e->getMessage();
        }
        $add('Mockups: nucleo de render del editor desplegado', $ok_mk, $detalle_mk);
    }

    /** UUID v4 para unique_key (sin depender del uuid privado de PMU_Sesion). */
    private function sesion_uuid_publico()
    {
        $datos = function_exists('random_bytes') ? random_bytes(16) : openssl_random_pseudo_bytes(16);
        $datos[6] = chr((ord($datos[6]) & 0x0f) | 0x40);
        $datos[8] = chr((ord($datos[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($datos), 4));
    }

    /**
     * T015: promocion del draft a linea del carrito (rename a {cart_item_key},
     * mismo sid) + congelado de las vistas aprobadas (mockup-{id}.webp 300x300,
     * webp que envia el cliente al agregar). Fail-safe: nunca tumba la compra.
     */
    public function carrito_promover($item_key, $product_id, $cantidad, $variacion = 0, $variacion2 = null)
    {
        $sid = isset($_POST['pmu_sid']) ? sanitize_text_field(wp_unslash((string)$_POST['pmu_sid'])) : '';
        $draft = isset($_POST['pmu_item_key']) ? sanitize_text_field(wp_unslash((string)$_POST['pmu_item_key'])) : '';
        if ($sid === '' || $draft === '') {
            return;
        }
        try {
            $sesion = $this->sesion();
            $sesion->promover($sid, $draft, $item_key);
            // RC4.6.13: tras el rename, la carpeta del item YA se llama
            // {cart_item_key}, pero los datos del carrito seguian apuntando al
            // `draft-` viejo (que ya no existe en disco). En el checkout,
            // `pedido_item_crear` leia ese draft huérfano: el staging fallaba
            // con `motor:sesion:item:ausente`, el fail-safe se lo tragaba y el
            // pedido NUNCA llegaba a `orders/` (no aparecia en Pedidos). Se
            // actualiza el item_key en el carrito para que todo el ciclo
            // (checkout, staging, promocion, re-edicion, etiquetas) use el
            // nombre real de la carpeta.
            if (function_exists('WC') && WC() && WC()->cart
                && isset(WC()->cart->cart_contents[$item_key])
                && is_array(WC()->cart->cart_contents[$item_key])) {
                WC()->cart->cart_contents[$item_key]['pmu_item_key'] = (string)$item_key;
            }
            // Congelar vistas aprobadas: el cliente envia {mockup_id: webp dataURL}
            // (lo que vio y aprobo en la galeria). Sin vistas validas el estado
            // queda sin_vista (venta habilitada, reintento al descargar).
            $mockups = isset($_POST['pmu_mockups']) ? json_decode(wp_unslash((string)$_POST['pmu_mockups']), true) : [];
            $congelados = 0;
            foreach ((array)$mockups as $mid => $dataurl) {
                $bytes = $this->dataurl_bytes((string)$dataurl);
                if ($bytes === '' || substr($bytes, 0, 4) !== 'RIFF' || strpos($bytes, 'WEBP') !== 8) {
                    continue; // solo webp real (contrato congelar_webp)
                }
                try {
                    $sesion->congelar_webp($sid, $item_key, (string)$mid, $bytes);
                    $congelados++;
                } catch (\Throwable $e) {
                    continue;
                }
            }
            if ($congelados > 0) {
                $manifest = $sesion->leer_manifest($sid, $item_key);
                if (is_array($manifest)) {
                    $manifest['preview_estado'] = PMU_Sesion::ESTADO_OK;
                    $sesion->guardar_manifest($sid, $item_key, $manifest);
                }
            }
            // Spec 035 (§3.5): la marca de "visto" que trae el cliente (las vistas que
            // MIRO). Se guarda APARTE de `mockup_vistas`, que son las CONGELADAS: la
            // primera es lo que reviso, la segunda lo que llego a renderizar. Con esto
            // la ficha no vuelve a exigirlas cuando el item cambie de clave.
            $vistasPost = isset($_POST['pmu_vistas']) ? json_decode(wp_unslash((string)$_POST['pmu_vistas']), true) : [];
            if (is_array($vistasPost) && $vistasPost) {
                try {
                    $sesion->anotar_vistos($sid, $item_key, $vistasPost);
                } catch (\Throwable $e) {
                    // La marca no persiste: el comprador vuelve a revisar. Nunca traba.
                }
            }
        } catch (\Throwable $e) {
            // La linea queda con meta; estado_preview() del manifest manda al descargar.
        }
    }

    /**
     * Spec 035 (§3.5): ids que el comprador ya VIO en ese item de la sesion.
     *
     * Lee el manifest directo (sin instanciar `PMU_Sesion`: la ficha no instancia
     * nada) y tolera cualquier fallo: sin marca el comprador revisa otra vez, que
     * es el lado seguro. PUBLICA: el arnes la ejercita sin `exit` (como
     * `biblioteca_ruta_imagen`).
     */
    public function vistos_de_item($sid, $item_key)
    {
        try {
            $ruta = $this->pmu_uploads()->manifest_sesion_item($sid, $item_key);
        } catch (\Throwable $e) {
            return [];
        }
        if (!is_file($ruta)) {
            return [];
        }
        $manifest = json_decode((string)@file_get_contents($ruta), true);
        $vistos = (is_array($manifest) && isset($manifest['vistos']) && is_array($manifest['vistos']))
            ? $manifest['vistos'] : [];
        $out = [];
        foreach ($vistos as $v) {
            $v = (string)$v;
            if ($v !== '') {
                $out[] = $v;
            }
        }
        return $out;
    }

    /** Decodifica un dataURL a bytes crudos ('' si no es data: valido). */
    private function dataurl_bytes($dataurl)
    {
        if (strpos((string)$dataurl, 'data:image/') !== 0) {
            return '';
        }
        $coma = strpos((string)$dataurl, ',');
        if ($coma === false) {
            return '';
        }
        $bin = base64_decode(substr((string)$dataurl, $coma + 1), true);
        return is_string($bin) ? $bin : '';
    }

    /**
     * T016 (re-edicion): link "Editar" en el carrito que vuelve a la ficha con
     * el `item_key` cargado (misma carpeta; el pool se reusa).
     */
    public function carrito_enlace_edicion($nombre, $item, $clave = '')
    {
        if (empty($item['pmu_item_key']) || empty($item['pmu_sid']) || !function_exists('get_permalink')) {
            return $nombre;
        }
        $pid = isset($item['product_id']) ? (int)$item['product_id'] : 0;
        if ($pid < 1 || $this->producto_pdf_slug($pid) === '') {
            return $nombre;
        }
        $url = add_query_arg(['pmu_item_key' => (string)$item['pmu_item_key']], get_permalink($pid));
        return $nombre . ' <a class="pmu-editar" href="' . esc_url($url) . '">Editar</a>';
    }

    /** T015: etiquetas `cliente` visibles en carrito/checkout (item Woo + espejo). */
    public function carrito_mostrar($datosVisibles, $datosCarrito)
    {
        if (empty($datosCarrito['pmu_item_key']) || empty($datosCarrito['pmu_sid'])) {
            return $datosVisibles;
        }
        $etiquetas = [];
        try {
            $sesion = $this->sesion();
            $manifest = $sesion->leer_manifest((string)$datosCarrito['pmu_sid'], (string)$datosCarrito['pmu_item_key']);
            foreach ((array)($manifest['valores'] ?? []) as $cid => $par) {
                $campo = $this->campo_por_id((int)$cid);
                $nombreCli = (is_array($campo) && isset($campo['datos']['nombre']))
                    ? (string)$campo['datos']['nombre'] : '';
                $titulo = $nombreCli !== '' ? $nombreCli : ('Campo ' . (int)$cid);
                $etiquetas[] = ['name' => $titulo, 'value' => sanitize_text_field((string)($par['cliente'] ?? ''))];
            }
        } catch (\Throwable $e) {
            return $datosVisibles;
        }
        return array_merge((array)$datosVisibles, $etiquetas);
    }

    /** T015: al quitar la linea, borrado quirurgico del item de sesion (ex-008). */
    public function carrito_quitar($item_key)
    {
        $cart = function_exists('WC') && WC() ? WC()->cart : null;
        if (!$cart || !method_exists($cart, 'get_cart_item')) {
            return;
        }
        $item = $cart->get_cart_item($item_key);
        if (empty($item['pmu_sid']) || empty($item['pmu_item_key'])) {
            return;
        }
        try {
            $this->sesion()->borrar_item((string)$item['pmu_sid'], (string)$item['pmu_item_key']);
        } catch (\Throwable $e) {
            // Fail-safe: el borrado de datos nunca tumba el flujo del carrito.
        }
    }

    /** T015: cantidad fija 1 en productos vinculados (cada item es un diseno unico). */
    public function cantidad_fija($cantidad, $producto = null)
    {
        if ($producto && function_exists('wc_get_product')) {
            $pid = method_exists($producto, 'get_id') ? (int)$producto->get_id() : 0;
            if ($pid > 0 && $this->producto_pdf_slug($pid) !== '') {
                return 1;
            }
        }
        return $cantidad;
    }

    /**
     * Manifiesto de linea del comprador (T031b): alta/lectura/promocion del
     * ciclo carrito -> pedido. El cableado a hooks Woo vive en spec 004.
     *
     * Estructura: tmp/cart/{linea}/manifest.json con pdf, personalizacion
     * canonica, pmu_hash, cantidad, creado y motor (version).
     */
    public function manifest_cart_leer($linea)
    {
        $ruta = $this->pmu_uploads()->manifest_cart($linea);
        if (!is_file($ruta)) {
            return null;
        }
        $datos = json_decode((string)@file_get_contents($ruta), true);
        return is_array($datos) ? $datos : null;
    }

    /** Alta de linea: crea tmp/cart/{linea}/ + manifest.json (escritura atomica). */
    public function manifest_cart_alta($linea, $pdf, array $personalizacion, $cantidad = 1)
    {
        $motor = $this->pmu_uploads();
        $dir = $motor->dir_tmp_cart($linea, true);
        $canonica = $this->personalizacion_canonica($personalizacion);
        $manifest = [
            'pdf' => $motor->nombre_seguro($pdf, 'manifest_cart_alta'),
            'personalizacion' => $canonica,
            'pmu_hash' => sha1(wp_json_encode($canonica)),
            'cantidad' => max(1, (int)$cantidad),
            'creado' => gmdate('Y-m-d\\TH:i:s\\Z'),
            'motor' => PERSONALIZADOR_PDF_VERSION,
        ];
        $tmp = $dir . DIRECTORY_SEPARATOR . 'manifest.json.tmp';
        file_put_contents($tmp, wp_json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        rename($tmp, $motor->manifest_cart($linea));
        return $manifest;
    }

    /** Forma canonica de la personalizacion: orden estable para pmu_hash. */
    private function personalizacion_canonica(array $personalizacion)
    {
        $canonica = [];
        foreach ($personalizacion as $id => $entrada) {
            $id = strtoupper((string)$id);
            if (!preg_match('/^[0-9A-F]{6}$/', $id) || !is_array($entrada)) {
                continue;
            }
            $canonica[$id] = [
                'default' => isset($entrada['default']) ? (string)$entrada['default'] : null,
                'value' => isset($entrada['value']) ? (string)$entrada['value'] : null,
                'preset' => isset($entrada['preset']) ? (string)$entrada['preset'] : null,
                'config' => isset($entrada['config']) ? (string)$entrada['config'] : null,
            ];
        }
        ksort($canonica);
        return $canonica;
    }

    /** Lee el analisis inmutable de un PDF (plan 008): analisis.json. Devuelve null si no hay geometria valida. */
    private function analisis_de($nombre)
    {
        $motor = $this->pmu_uploads();
        $ruta = $motor->ruta_analisis($nombre);
        $datos = null;
        if (is_file($ruta)) {
            try {
                $datos = Metadata::cargar($ruta);
            } catch (\Throwable $e) {
                $datos = null;
            }
        }
        if (!is_array($datos) || !isset($datos['grupos']) || !is_array($datos['grupos'])) {
            return null;
        }
        foreach ((array)$datos['grupos'] as $g) {
            if (!is_array($g) || !Metadata::idValido(isset($g['id']) ? $g['id'] : null)) {
                return null;
            }
        }
        return $datos;
    }

    /** Config editable del PDF (plan 008): config.json via motor (con defaults). */
    private function config_de($nombre)
    {
        try {
            return $this->pmu_uploads()->leer_config($nombre);
        } catch (\Throwable $e) {
            return ['activo' => false, 'productos' => [], 'campos_ids' => [], 'placeholders' => []];
        }
    }

    /**
     * Fusiona analisis (geometria) + config (mapeos) en la vista que usa la
     * consola y el puente: grupos del analisis con default/value/preset/config
     * derivados del mapeo placeholders[id] (tipo/preset/value/settings).
     * Devuelve ['analisis'=>..., 'config'=>..., 'grupos'=>...] o null sin analisis.
     */
    private function vista_grupos($nombre)
    {
        $analisis = $this->analisis_de($nombre);
        if (!$analisis) {
            return null;
        }
        $config = $this->config_de($nombre);
        $mapa = isset($config['placeholders']) && is_array($config['placeholders'])
            ? $config['placeholders'] : [];
        $grupos = [];
        foreach ((array)($analisis['grupos'] ?? []) as $g) {
            $gid = isset($g['id']) ? $g['id'] : '';
            $m = isset($mapa[$gid]) && is_array($mapa[$gid]) ? $mapa[$gid] : null;
            $value = $m !== null && isset($m['value']) ? (string)$m['value'] : null;
            $preset = $m !== null && isset($m['preset']) && $m['preset'] !== '' ? (string)$m['preset'] : null;
            $settings = $m !== null && isset($m['settings']) ? (string)$m['settings'] : null;
            $tipo = $m !== null && isset($m['tipo']) ? (string)$m['tipo'] : null;
            $g['default'] = ($value !== null && $value !== '') || ($preset !== null && $preset !== '') ? ($tipo !== null && $tipo !== '' ? $tipo : 'texto') : null;
            $g['value'] = ($value !== null && $value !== '') ? $value : null;
            $g['preset'] = $preset;
            $g['config'] = ($settings !== null && $settings !== '') ? $settings : null;
            // RC4.6.11: `repetir` se fusiona en la vista del grupo (igual que
            // `datos_pdf_render`): la consola lo lee de aca y el checkbox
            // "Repetir por placeholder" deja de depender de una variable sin
            // definir (quedaba SIEMPRE desmarcado al recargar).
            $g['repetir'] = $m !== null && !empty($m['repetir']);
            $grupos[] = $g;
        }
        // Envolturas (PowerClip) v2: claves/formas por grupo. La consola las
        // usa para el campo "Envoltura" y el render para embeber la forma por
        // defecto (una por grupo) sin mandar el archivo.
        $envs = ['disponible' => false, 'formas' => [], 'defecto' => [], 'usos' => [], 'excepciones' => []];
        try {
            $envs = $this->pmu_uploads()->envoltura_claves($nombre);
        } catch (\Throwable $e) {
            // Sin archivo o sin permisos: se comporta como "no disponible".
        }
        foreach ($grupos as $i => $g) {
            $gid = (string)$g['id'];
            $grupos[$i]['envoltura'] = [
                'disponible' => !empty($envs['disponible']),
                'formas' => isset($envs['formas'][$gid]) ? (int)$envs['formas'][$gid] : 0,
                'defecto' => isset($envs['defecto'][$gid]) ? (int)$envs['defecto'][$gid] : 0,
                'usos' => isset($envs['usos'][$gid]) ? array_values((array)$envs['usos'][$gid]) : [],
                'excepciones' => isset($envs['excepciones'][$gid]) ? (array)$envs['excepciones'][$gid] : [],
            ];
        }
        $analisis['grupos'] = $grupos;
        return ['analisis' => $analisis, 'config' => $config, 'grupos' => $grupos, 'envolturas' => $envs];
    }

    /* ==================== Campos reutilizables (spec 004) ==================== */

    /**
     * Normaliza una tupla de campo desde POST: [id, titulo_cliente, tipo,
     * etiquetas[], texto_ayuda, visible, contenido, css, script].
     * Lanza motor:campos:... ante tipo o contenido invalidos.
     */
    private function campo_desde_post(array $fuente)
    {
        $leer = function ($k) use ($fuente) {
            return isset($fuente[$k]) ? (string)$fuente[$k] : '';
        };
        $corta = function ($t, $n) {
            $t = trim(strip_tags((string)$t));
            return function_exists('mb_substr') ? mb_substr($t, 0, $n, 'UTF-8') : substr($t, 0, $n);
        };
        // Spec 018 (F2): el cargador viene solo del campo.js (legacy: se lee si existe pero no se escribe).
        return [
            'datos' => [
                'nombre' => $corta($leer('nombre'), 200),
                'descripcion' => $corta($leer('descripcion'), 500),
                'titulo_cliente' => $corta($leer('titulo_cliente'), 200),
                // Relleno IA (inpainting): opt-in del campo + motor por defecto.
                'relleno_ia' => $leer('relleno_ia') !== '',
                'ia_motor' => $leer('ia_motor'),
            ],
            // `html` es el nombre nuevo; `contenido` sigue aceptandose (UI v1).
            'htm' => $leer('html') !== '' ? $leer('html') : $leer('contenido'),
            'css' => $leer('css'),
            'js' => $leer('js') !== '' ? $leer('js') : $leer('script'),
        ];
    }

    /** Lista de campos activos: id => tupla de 10 slots (tombstones fuera). */
    public function cargar_campos($incluir_bajas = false)
    {
        $campos = $this->pmu_uploads()->campo_listar($incluir_bajas);
        $uso = [];
        foreach ($this->pdfs_subidos() as $archivo) {
            $cfg = $this->config_de(preg_replace('/\.pdf$/i', '', $archivo));
            $elegidos = isset($cfg['campos_ids']) && is_array($cfg['campos_ids']) ? $cfg['campos_ids'] : [];
            $plano = '';
            foreach ((array) (isset($cfg['placeholders']) ? $cfg['placeholders'] : []) as $m) {
                if (is_array($m)) {
                    $plano .= ' ' . (isset($m['value']) ? (string) $m['value'] : '')
                        . ' ' . (isset($m['settings']) ? (string) $m['settings'] : '');
                }
            }
            foreach ($elegidos as $cid) {
                $cid = (int)$cid;
                if ($cid < 1) {
                    continue;
                }
                if (!isset($uso[$cid])) {
                    $uso[$cid] = ['pdfs' => [], 'refs' => 0];
                }
                $uso[$cid]['pdfs'][$archivo] = true;
                if (preg_match_all('/\[campo' . $cid . '\]/', $plano, $c2)) {
                    $uso[$cid]['refs'] += count($c2[0]);
                }
            }
        }
        foreach ($campos as $id => &$c) {
            $u = isset($uso[$id]) ? $uso[$id] : ['pdfs' => [], 'refs' => 0];
            $c['usado_en'] = array_keys($u['pdfs']);
            $c['usado_pdf_n'] = count($c['usado_en']);
            $c['usado_refs'] = (int) $u['refs'];
        }
        unset($c);
        return $campos;
    }

    /**
     * Campos activos para la ficha y la consola actual: id => tupla de 10
     * slots, **adaptador transitorio** del formato v2 (spec 012, T005). El
     * almacenamiento ya es v2; la tupla se conserva para no romper
     * `campos_panel()` ni `admin/campos.php`, que la adoptan en F1/F2.
     * Slot 2 = tipo del campo (spec 015; antes era la plantilla de origen). El
     * slot 3 (`etiquetas`) queda vacio: las categorias se fueron del formato (D9).
     * Avisa solo si el catalogo es ilegible (la v1 se retiro en 4.6.3: nunca se
     * publico, asi que no hay nada que migrar).
     * @return array [id => tupla, aviso|null]
     */
    private function campos_activos()
    {
        $aviso = null;
        // El aviso sale del indice canonico (misma lectura que el CRUD, con la
        // migracion one-shot del layout ya aplicada).
        $indice = $this->pmu_uploads()->indice_campos();
        if (!is_array($indice) || !isset($indice['items']) || !is_array($indice['items'])) {
            $aviso = 'motor:listar:catalogo:invalido:campos';
        }
        // Spec 020 (B4): se devuelven las filas v2 tal cual (`[id => fila]`).
        // Antes se armaba la tupla de 10 slots (formato v1, eliminado).
        return [$this->pmu_uploads()->campo_listar(), $aviso];
    }

    /** Guarda un campo (alta o edicion). Responde JSON o redirige. */
    public function handle_campo_guardar()
    {
        $this->seguridad('personalizador_pdf_campo');
        $id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
        // El tipo: en el ALTA elige la plantilla por defecto; en edicion CORRIGE
        // el declarado (spec 018 D4). Declara, no enruta (015 D11).
        $tipo = isset($_POST['tipo']) ? (string) $_POST['tipo'] : '';
        try {
            // wp_unslash: WP aplica add_magic_quotes a $_POST (AGENTS §11); sin
            // esto el JSON del campo llega escapado y el guardado falla.
            $c = $this->campo_desde_post(wp_unslash($_POST));
            if ($id > 0) {
                $this->pmu_uploads()->campo_editar($id, $c['datos'], $c['htm'], $c['css'], $c['js'],
                    $tipo !== '' ? $tipo : null);
            } else {
                // Alta desde el tipo: si el POST no trae codigo propio, la plantilla
                // de ese tipo deja el formulario preparado (T015/D5).
                $base = $this->plantilla_campo($tipo);
                if ($c['htm'] === '') {
                    $c['htm'] = $base['htm'];
                    $c['css'] = $base['css'];
                    $c['js'] = $base['js'];
                }
                $id = $this->pmu_uploads()->campo_alta($tipo, $c['datos'], $c['htm'], $c['css'], $c['js']);
            }
        } catch (\Throwable $e) {
            $this->responder(false, [], $e->getMessage());
        }
        $guardado = $this->campo_guardado($id);
        $this->responder(true, ['id' => $id, 'ec_campo' => $id, 'tab' => 'campos',
            'campo' => $guardado,
            'html' => $guardado ? $this->fila_campo_html($id, $guardado) : '',
            'form' => $guardado ? $this->form_campo_html($id, $guardado, esc_url(admin_url('admin-post.php'))) : '']);
    }

    /**
     * Las 3 plantillas base de un campo (spec 012, T015 / D5). Solo dejan el
     * formulario **prepared**: el admin edita el HTML, el CSS y el JS a su medida
     * (FR-016). Devuelve ['htm','css','js']; plantilla desconocida o
     * vacia = campo en blanco.
     */
    public function plantilla_campo($plantilla)
    {
    $espejo = <<<'JS'
function (ctx, root) {
    var i = root.querySelector('[data-rol="valor"]');
    if (!i) { return; }
    function publicar() { ctx.set(ctx.id, { valor: i.value, cliente: i.value }); }
    i.addEventListener('input', publicar);
    i.addEventListener('change', publicar);
    publicar();
}
JS;
    $vacío = ['htm' => '', 'css' => '', 'js' => ''];
    switch ((string)$plantilla) {
        case 'texto':
            return [
                'htm' => "<label class=\"pmu-et\">Escribi tu texto</label>\n"
                    . "<input type=\"text\" data-rol=\"valor\" placeholder=\"tu texto\">",
                'css' => '',
                'js' => $espejo,
            ];
        case 'opciones':
            // Spec 015 T011 / FR-010. La diferencia con `texto` NO es el HTML:
            // los tres tipos usan la misma estructura (HTML + JS/CSS opcional).
            // Lo que cambia es QUE DEVUELVE el campo: aca el `valor` es el objeto
            // de overrides de TextMuy serializado, que el render parsea y fusiona
            // sobre el preset del hueco (`items[].overrides`).
            $htmOpciones = <<<'HTML'
<p class="pmu-et">Elegi el diseno:</p>
<div class="pmu-opciones" data-pmu-opciones></div>
HTML;
            $cssOpciones = <<<'CSS'
.pmu-opciones{display:flex;flex-wrap:wrap;gap:8px}
.pmu-opciones-btn{padding:8px 12px;border:2px solid #999;border-radius:6px;
    background:#fff;cursor:pointer}
.pmu-opciones-btn[aria-pressed="true"]{border-color:#2271b1;background:#eaf3fb}
CSS;
            $jsOpciones = <<<'JS'
function (ctx, root) {
    /* PLANTILLA "Opciones (Overrides)" — solo edita la lista OPCIONES, que esta
     * aca adentro porque el sandbox del servidor exige que el campo.js empiece
     * con `function` (ver validar_script_campo).
     *
     * Que es este tipo: el `valor` que devuelve el campo NO es un texto para
     * imprimir, es un OBJETO DE OVERRIDES de TextMuy serializado. El render lo
     * parsea (JSON.parse) y lo fusiona sobre el preset del hueco, asi que lo que
     * el cliente elige termina siendo el estilo del PDF.
     *
     * Las claves son las de TextMuy (fill / outline / shadow / icon / background /
     * ...): copialas de la galeria de estilos. Los ids de imagen son los numeros
     * de `uploads/pmu/img/img.json`.
     *
     * OJO: el `valor` es SIEMPRE un string. Si lo mandas como objeto, el PDF
     * muestra literalmente "[object Object]" (ver AGENTS.md seccion 11). */
    var OPCIONES = [
        {
            cliente: 'Diseno: Alegre',
            overrides: {
                shadow: { outer: { active: true, size: 0.18, strength: 0.75, angle: 90 } }
            }
        },
        {
            cliente: 'Diseno: Nocturno',
            overrides: {
                shadow: { outer: { active: true, size: 0.32, strength: 0.50, angle: 0 } }
            }
        }
    ];

    var caja = root.querySelector('[data-pmu-opciones]');
    if (!caja) { return; }
    var botones = [];

    function publicar(i) {
        var op = OPCIONES[i] || {};
        ctx.set(ctx.id, {
            valor: JSON.stringify(op.overrides || {}),
            cliente: op.cliente || ''
        });
        botones.forEach(function (b, n) {
            b.setAttribute('aria-pressed', n === i ? 'true' : 'false');
        });
    }

    OPCIONES.forEach(function (op, i) {
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'pmu-opciones-btn';
        b.textContent = op.cliente || ('Opcion ' + (i + 1));
        b.addEventListener('click', function () { publicar(i); });
        caja.appendChild(b);
        botones.push(b);
    });

    publicar(0); // valor inicial: el campo nunca queda vacio
}
JS;
            return [
                'htm' => $htmOpciones,
                'css' => $cssOpciones,
                'js' => $jsOpciones,
            ];
        case 'imagen':
            // Spec 018 (D1): el cargador se declara EN EL CAMPO — un contenedor en
            // el HTML y un `campo.js` que lo monta con `PMU_API`. La clave
            // `datos.json:cargador` queda como LEGACY (campos viejos sin
            // `campo.js`), asi que la plantilla nueva NO la escribe.
            $htmImagen = <<<'HTML'
<p class="pmu-et">Subi tu foto</p>
<div data-pmu-cargador></div>
HTML;
            $jsImagen = <<<'JS'
function (ctx, root) {
    /* PLANTILLA "Imagen (cargador)" — edita RANURAS a tu medida: una entrada por
     * foto (`w`, `h`, `forma` = auto|rectangulo|circulo|cuadrado|ovalo, `min`,
     * `max`, `r` = 0|1 para girar, `size` = 1, `ox` = 0, `oy` = 0). El
     * contenedor de arriba (`[data-pmu-cargador]`) es donde se dibuja el boton de
     * subir; `PMU_API.montarCargador` ya monta el componente y publica los ids.
     *
     * TAMANO (spec 019, opcional): `phsize: 1` toma el tamano del hueco del grupo
     * asociado en el PDF y `phsize: 2` el doble (acotado a 3000 px). Con
     * `phsize: 0` (default) se usan los `w`/`h` de abajo.
     *
     * TRANSPARENCIA (spec 027, opcional): `transp: 'no'` = el fondo del recorte
     * NUNCA es transparente (se usa blanco puro o el color que elija el
     * comprador). `transp: 'si'` = se respeta la transparencia de la foto
     * (solo si la imagen la tiene de verdad). SIN `transp` = el comprador
     * decide con el boton "damero" (comportamiento actual). */
    var RANURAS = [
        { w: 1000, h: 1000, forma: 'auto', min: 1, max: 1, phsize: 1, r: 0, transp: 'no' }
    ];
    var cont = root.querySelector('[data-pmu-cargador]');
    if (!cont) {
        // Sin contenedor no hay donde dibujar: se avisa CON LA CAUSA.
        console.warn('[PMU] el campo no tiene <div data-pmu-cargador></div> en su HTML.');
        ctx.set(ctx.id, { valor: null, cliente: '' });
        return;
    }
    if (!window.PMU_API || !window.CargadorPMU) {
        console.warn('[PMU] falta PMU_API o CargadorPMU en la ficha: el cargador no se monto.');
        ctx.set(ctx.id, { valor: null, cliente: '' });
        return;
    }
    var cargador = window.PMU_API.montarCargador(cont, {
        campo: ctx,
        ranuras: RANURAS,
        onChange: function (est) {
            ctx.set(ctx.id, { valor: est.ids || null, cliente: '' });
        }
    });
    if (!cargador) {
        // Red de seguridad (D8): sin componente montado el campo se declara VACIO
        // (existe y no tiene fotos), que no es lo mismo que no tener el campo.
        console.warn('[PMU] el cargador no se monto: revisa RANURAS en este campo.js.');
        ctx.set(ctx.id, { valor: null, cliente: '' });
    }
}
JS;
            return [
                'htm' => $htmImagen,
                'css' => '',
                'js' => $jsImagen,
            ];
    }
    return $vacío;
}

    /** Duplica un campo a un id NUEVO (T016). */
    public function handle_campo_duplicar()
    {
        $this->seguridad('personalizador_pdf_campo');
        $id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
        try {
            $nuevo = $this->pmu_uploads()->campo_duplicar($id);
        } catch (\Throwable $e) {
            $this->responder(false, [], $e->getMessage());
        }
        $guardado = $this->campo_guardado($nuevo);
        $this->responder(true, ['id' => $nuevo, 'campo' => $guardado,
            'html' => $guardado ? $this->fila_campo_html($nuevo, $guardado) : '',
            'form' => $guardado ? $this->form_campo_html($nuevo, $guardado, esc_url(admin_url('admin-post.php'))) : '']);
    }

    /**
     * Guarda el CSS/JS global del plugin (spec 012, T020, FR-023/FR-024). Un
     * solo archivo para todo el plugin: lo edita el admin una vez desde la
     * pestana Campos y lo carga toda ficha con >=1 campo.
     */
    public function handle_campo_global()
    {
        $this->seguridad('personalizador_pdf_campo');
        $motor = $this->pmu_uploads();
        $css = isset($_POST['global_css']) ? (string) wp_unslash($_POST['global_css']) : '';
        $js = isset($_POST['global_js']) ? (string) wp_unslash($_POST['global_js']) : '';
        try {
            $motor->guardar_global($css, $js);
        } catch (\Throwable $e) {
            $this->responder(false, [], $e->getMessage());
        }
        $this->responder(true, ['tab' => 'campos', 'global' => true]);
    }

    /**
     * Fila v2 de un campo tal como la ve la consola (spec 012, FR-002): el
     * navegador repinta con lo que devuelve el servidor, no con lo del formulario.
     */
    public function campo_guardado($id)
    {
        $todos = $this->cargar_campos();
        return isset($todos[(int)$id]) ? $todos[(int)$id] : null;
    }

    /**
     * HTML de la fila (resumen) de un campo. **Fuente unica del
     * markup**: la usan `admin/campos.php` y la respuesta JSON del alta, para que
     * el navegador inserte exactamente lo mismo que el servidor (sin duplicar la
     * plantilla en JS). El formulario NO va aqui: es `form_campo_html()` y vive
     * dormido en `#ec-campo-forms` (spec 013, T002).
     *
     * @param int   $cid
     * @param array $c Fila v2 de cargar_campos().
     */
    public function fila_campo_html($cid, array $c)
    {
        $d = $c['datos'];
        // El form de BAJA vive en la fila, asi que `$post` sigue haciendo falta
        // aca: sin esto el action queda vacio y el POST se va a la pagina actual
        // en vez de a admin-post.php (la baja deja de funcionar).
        $post = esc_url(admin_url('admin-post.php'));
        $tipo = isset($c['tipo']) ? (string) $c['tipo'] : '';
        ob_start();
        ?>
                <tr data-id="<?php echo (int)$cid; ?>" data-tipo="<?php echo esc_attr($tipo); ?>"
                    data-modificado="<?php echo (int)$c['modificado']; ?>"
                    data-creado="<?php echo esc_attr($c['creado']); ?>">
                    <td><strong><?php echo (int)$cid; ?></strong></td>
                    <td class="ec-c-nombre">
                        <?php // Misma estructura que arma `pintarFila()` en el JS: si
                              // divergieran, una fila pintada y una del alta se
                              // verian distinto (y los tests no podrian leerlas
                              // con el mismo selector). ?>
                        <span class="ec-c-nombre-txt"><?php echo esc_html($d['nombre'] !== '' ? $d['nombre'] : '(sin nombre)'); ?></span>
                        <?php // El titulo al comprador y la nota interna no ocupan columna
                              // propia: van debajo del nombre (spec 015 T006), asi se
                              // ve de un vistazo que ve el cliente y para que sirve. ?>
                        <?php if ($d['titulo_cliente'] !== '' || $d['descripcion'] !== '') : ?>
                            <span class="ec-c-sub">
                                <?php $pie = array_filter([
                                    $d['titulo_cliente'] !== '' ? 'Cliente: ' . $d['titulo_cliente'] : '',
                                    $d['descripcion'] !== '' ? $d['descripcion'] : '',
                                ]); ?>
                                <?php echo esc_html(implode(' · ', $pie)); ?>
                            </span>
                        <?php endif; ?>
                    </td>
                    <td><code class="ec-c-tipo"><?php echo esc_html($tipo !== '' ? $tipo : '-'); ?></code></td>
                    <td class="ec-c-uso" title="<?php
                            $detalle = [];
                            if (!empty($c['usado_en'])) {
                                $detalle[] = 'PDF: ' . implode(', ', $c['usado_en']);
                            }
                            $detalle[] = 'mapeos [campoN]: ' . (int)$c['usado_refs'];
                            $detalle[] = 'modificado: ' . ($c['modificado'] ? gmdate('Y-m-d H:i', (int)$c['modificado']) . ' UTC' : 'n/d');
                            echo esc_attr(implode(' | ', $detalle));
                        ?>"><?php
                            echo (int)$c['usado_pdf_n'];
                            echo (int)$c['usado_pdf_n'] === 1 ? ' PDF' : ' PDFs';
                            if (!empty($c['usado_refs'])) {
                                echo ' (' . (int)$c['usado_refs'] . ' [campoN])';
                            }
                        ?></td>
                    <td class="ec-c-acciones">
                        <?php /* Iconos del core (dashicons): los botones de texto
                               pesan mas que toda la fila. El title/aria-label
                               queda siempre, y el texto va a screen-reader. La
                               estrella salio en la spec 015 (D10). */ ?>
                        <button type="button" class="button button-small ec-editar"
                            title="Editar el campo" aria-label="Editar el campo">
                            <span class="dashicons dashicons-edit" aria-hidden="true"></span>
                            <span class="screen-reader-text">Editar</span>
                        </button>
                        <button type="button" class="button button-small ec-probar"
                            title="Ver como lo vera el comprador" aria-label="Ver como lo vera el comprador">
                            <span class="dashicons dashicons-visibility" aria-hidden="true"></span>
                            <span class="screen-reader-text">Probar</span>
                        </button>
                        <button type="button" class="button button-small ec-duplicar"
                            title="Crear una copia con un id nuevo" aria-label="Duplicar el campo">
                            <span class="dashicons dashicons-admin-page" aria-hidden="true"></span>
                            <span class="screen-reader-text">Duplicar</span>
                        </button>
                        <form method="post" action="<?php echo $post; ?>" class="ec-form-campo-baja">
                            <input type="hidden" name="action" value="personalizador_pdf_campo_baja">
                            <input type="hidden" name="id" value="<?php echo (int)$cid; ?>">
                            <?php wp_nonce_field('personalizador_pdf_campo'); ?>
                            <button type="submit" class="button button-small button-link-delete"
                                title="Dar de baja (despues se puede restaurar)"
                                aria-label="Dar de baja el campo">
                                <span class="dashicons dashicons-trash" aria-hidden="true"></span>
                                <span class="screen-reader-text">Baja</span>
                            </button>
                        </form>
                    </td>
                </tr>
        <?php
        $resumen = (string) ob_get_clean();
        return $resumen;
    }

    /**
     * Formulario de edicion de un campo. Vive FUERA de la tabla, en un
     * `<div data-form="{id}">` dormido (spec 013, T002): al abrir el drawer el
     * JS lo mueve dentro. Asi el `<tbody>` contiene SOLO filas de campo y el
     * editor no queda pegado a la suya, que era lo que obligaba a los filtros y
     * al orden a arrastrarlo.
     *
     * **Fuente unica del markup**, como `fila_campo_html()`: lo usan la pagina
     * (`forms_campos_html()`) y la respuesta JSON del alta/duplicado (clave
     * `form`), para que el navegador inserte exactamente lo mismo que el
     * servidor.
     */
    public function form_campo_html($cid, array $c, $post)
    {
        $d = $c['datos'];
        $tipo = isset($c['tipo']) ? (string) $c['tipo'] : '';
        $etiquetas = ['texto' => 'Texto', 'imagen' => 'Imagen', 'opciones' => 'Opciones (Overrides)'];
        ob_start();
        ?>
                <div class="ec-campo-form" data-form="<?php echo (int)$cid; ?>" hidden>
                    <form method="post" action="<?php echo $post; ?>" class="ec-form-campo">
                        <input type="hidden" name="action" value="personalizador_pdf_campo">
                        <input type="hidden" name="id" value="<?php echo (int)$cid; ?>">
                        <?php wp_nonce_field('personalizador_pdf_campo'); ?>
                        <table class="form-table">
                                <tr><th><label>Tipo</label></th>
                                    <td>
                                        <?php // Spec 018 (F2): tipo editable en edicion; declara, no enruta. ?>
                                        <select name="tipo" class="regular-text">
                                            <option value="">Sin tipo</option>
                                            <option value="texto" <?php selected($tipo, 'texto'); ?>>Texto</option>
                                            <option value="imagen" <?php selected($tipo, 'imagen'); ?>>Imagen</option>
                                            <option value="opciones" <?php selected($tipo, 'opciones'); ?>>Opciones (Overrides)</option>
                                        </select>
                                        <?php // Spec 018 (T010): rellena HTML/CSS/JS con la plantilla del
                                              // tipo elegido, en el cliente (las plantillas viajan en
                                              // PersonalizadorPDF.plantillas). Pide confirmacion. ?>
                                        <button type="button" class="button ec-c-plantilla">Cargar la plantilla de este tipo</button>
                                        <p class="description">Reemplaza el HTML, el CSS y el JS de este campo por los de la plantilla del tipo elegido.</p>
                                        <?php if ($tipo !== '') : ?>
                                            <span class="description"><?php echo esc_html($etiquetas[$tipo] ?? $tipo); ?>.
                                                <?php
                                                echo $tipo === 'opciones'
                                                    ? ' Su <code>valor</code> es un objeto de overrides de TextMuy en JSON, y va en <code>settings</code>, no en <code>value</code>.'
                                                    : ($tipo === 'imagen'
                                                        ? ' Su <code>valor</code> son los ids de las fotos que sube el comprador.'
                                                        : ' Su <code>valor</code> es texto y va en <code>value</code>.');
                                                ?>
                                            </span>
                                        <?php else : ?>
                                            <span class="description">Este campo se creo sin tipo (indice anterior a la v3): elige uno al duplicarlo.</span>
                                        <?php endif; ?>
                                    </td></tr>
                                <tr><th><label>Nombre</label></th>
                                    <td><input name="nombre" class="regular-text" value="<?php echo esc_attr($d['nombre']); ?>">
                                        <p class="description">Como lo ves vos en esta consola.</p></td></tr>
                                <tr><th><label>Titulo para el comprador</label></th>
                                    <td><input name="titulo_cliente" class="regular-text" value="<?php echo esc_attr($d['titulo_cliente']); ?>">
                                        <p class="description">La etiqueta del carrito y el pedido. Vacio = no se anuncia.</p></td></tr>
                                <tr><th><label>Descripcion</label></th>
                                    <td><input name="descripcion" class="regular-text" value="<?php echo esc_attr($d['descripcion']); ?>">
                                        <p class="description">Nota interna; no la ve el comprador.</p></td></tr>
                                <tr><th><label>Relleno IA</label></th>
                                    <td><label><input type="checkbox" name="relleno_ia" value="1" <?php checked(!empty($d['relleno_ia'])); ?>> Habilitar el boton "Relleno IA" en la ficha</label>
                                        <p class="description">Solo campos de imagen. El comprador puede rellenar los huecos transparentes con IA (MAT) cuando el fondo es automatico. Requiere el Servicio IA de la PC disponible.</p>
                                        <p><label>Motor por defecto
                                            <select name="ia_motor">
                                                <?php
                                                $motores = ['mat' => 'MAT (calidad para huecos grandes)', 'lama' => 'LaMa (rapido)'];
                                                $motorActual = isset($d['ia_motor']) ? (string)$d['ia_motor'] : 'mat';
                                                foreach ($motores as $mv => $mt) :
                                                    ?>
                                                    <option value="<?php echo esc_attr($mv); ?>" <?php selected($motorActual, $mv); ?>><?php echo esc_html($mt); ?></option>
                                                <?php endforeach; ?>
                                            </select></label>
                                        </p></td></tr>
                                <tr><th><label>HTML</label></th>
                                    <td><textarea name="html" rows="6" class="large-text code"><?php echo esc_textarea($c['htm']); ?></textarea>
                                        <p class="description">Lo que ve el comprador. <code>data-rol="valor"</code> marca el control que publica el valor.</p></td></tr>
                                <tr><th><label>CSS propio</label></th>
                                    <td><textarea name="css" rows="4" class="large-text code"><?php echo esc_textarea($c['css']); ?></textarea>
                                        <p class="description">Solo si el campo se sale del estilo global.</p></td></tr>
                                <tr><th><label>JS propio</label></th>
                                    <td><textarea name="js" rows="6" class="large-text code"><?php echo esc_textarea($c['js']); ?></textarea>
                                        <p class="description"><code>function(ctx, root){ ... }</code>. <code>ctx.set(id, {valor, cliente})</code> publica.</p></td></tr>
                            </table>
                        <div class="ec-form-acciones">
                            <button type="submit" class="button button-primary">Guardar cambios</button>
                            <button type="button" class="button ec-cancelar">Cancelar</button>
                            <span class="ec-campo-status" aria-live="polite"></span>
                        </div>
                    </form>
                </div>
        <?php
        return (string) ob_get_clean();
    }

    /**
     * Formularios de edicion de TODOS los campos activos, uno por `<div>`
     * dormido (spec 013, T002). La pagina los imprime una sola vez; el drawer
     * mueve dentro el que corresponde. El alta y el duplicado agregan el suyo
     * con la clave `form` de la respuesta JSON.
     *
     * @param array $campos Resultado de cargar_campos() (sin las bajas).
     */
    public function forms_campos_html($campos, $post)
    {
        $salida = '';
        foreach ($campos as $cid => $c) {
            $salida .= $this->form_campo_html($cid, $c, $post);
        }
        return $salida;
    }

    /** Restaura un campo dado de baja (conserva sus archivos). Responde JSON. */
    public function handle_campo_restaurar()
    {
        $this->seguridad('personalizador_pdf_campo');
        $id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
        try {
            $this->pmu_uploads()->campo_restaurar($id);
        } catch (\Throwable $e) {
            $this->responder(false, [], $e->getMessage());
        }
        $this->responder(true, ['id' => $id, 'ec_campo' => $id, 'tab' => 'campos']);
    }

    /**
        }
        $this->responder(true, [
            "hecho" => true,
            'campos' => (int)($res['campos'] ?? 0),
            'bajas' => (int)($res['bajas'] ?? 0),
            'motivo' => (string)($res['motivo'] ?? ''),
        ]);
    }
        /* @deprecated v1 (spec 004) */
    /* v1 de handle_campo_guardar sustituido arriba (T005); se borra en F1. */

    /** Da de baja un campo (tombstone). Responde JSON o redirige. */
    public function handle_campo_baja()
    {
        $this->seguridad('personalizador_pdf_campo');
        $id = isset($_POST['id']) ? (int)$_POST['id'] : 0;
        try {
            $this->pmu_uploads()->campo_baja($id);
        } catch (\Throwable $e) {
            $this->responder(false, [], $e->getMessage());
        }
        $this->responder(true, ['id' => $id, 'ec_campo_baja' => $id, 'tab' => 'campos']);
    }

    /* ==================== Mockups: fotos del admin (spec 004, T007) ==================== */

    /**
     * Sube una foto de mockup del admin: pdfs/{nombre}/mockups/{archivo}.
     * Ambito de datos del producto (sin catalogo). Allowlist de extensiones.
     */
    public function handle_mockup_subir()
    {
        $this->seguridad('personalizador_pdf_mockup_subir');
        $archivo = isset($_POST['archivo']) ? sanitize_file_name($_POST['archivo']) : '';
        if (!$archivo || !is_file($this->ruta_pdf($archivo))) {
            $this->responder(false, [], 'pdf_inexistente');
        }
        if (empty($_FILES['foto']) || !is_array($_FILES['foto'])
            || ($_FILES['foto']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $this->responder(false, [], 'no_file');
        }
        $file = $_FILES['foto'];
        $nombre = sanitize_file_name((string)$file['name']);
        $ext = strtolower(pathinfo($nombre, PATHINFO_EXTENSION));
        if (!in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'webp'], true)) {
            $this->responder(false, [], 'formato');
        }
        $dir = $this->pmu_uploads()->dir_mockups($this->nombre_de($archivo), true);
        $base = $this->pmu_uploads()->nombre_seguro(
            pathinfo($nombre, PATHINFO_FILENAME),
            'mockup_subir'
        );
        $destino = $dir . DIRECTORY_SEPARATOR . $base . '.' . $ext;
        $k = 2;
        while (is_file($destino)) {
            $destino = $dir . DIRECTORY_SEPARATOR . $base . '-' . $k++ . '.' . $ext;
        }
        // file_get_contents en vez de move_uploaded_file: el tmp de la subida
        // es legible en CLI (tests) y en WP; evita el chequeo is_uploaded_file.
        $bytes = @file_get_contents((string)$file['tmp_name']);
        if ($bytes === false || $bytes === '' || @file_put_contents($destino, $bytes) === false) {
            $this->responder(false, [], 'move');
        }
        $this->responder(true, [
            'fotos' => $this->mockup_fotos_lista($this->nombre_de($archivo)),
        ]);
    }

    /** Borra una foto de mockup del admin (dentro de pdfs/{nombre}/mockups/). */
    public function handle_mockup_borrar()
    {
        $this->seguridad('personalizador_pdf_mockup_borrar');
        $archivo = isset($_POST['archivo']) ? sanitize_file_name($_POST['archivo']) : '';
        $foto = isset($_POST['foto']) ? basename((string)$_POST['foto']) : '';
        if (!$archivo || !is_file($this->ruta_pdf($archivo)) || $foto === '') {
            $this->responder(false, [], 'datos_invalidos');
        }
        $ruta = $this->pmu_uploads()->ruta_mockup($this->nombre_de($archivo), $foto);
        if (!is_file($ruta) || !@unlink($ruta)) {
            $this->responder(false, [], 'foto_inexistente');
        }
        $this->responder(true, [
            'fotos' => $this->mockup_fotos_lista($this->nombre_de($archivo)),
        ]);
    }

    /**
     * Guarda SOLO los mockups (y preview_omisible) del PDF: endpoint propio del
     * editor (action=personalizador_pdf_mockups). Nunca toca activo, productos,
     * campos ni mapeos: guardar_config parte del config vigente y solo pisa las
     * claves que recibe.
     */
    public function handle_mockups_guardar()
    {
        $this->seguridad('personalizador_pdf_mockups');
        $archivo = isset($_POST['archivo']) ? sanitize_file_name($_POST['archivo']) : '';
        if (!$archivo || !is_file($this->ruta_pdf($archivo))) {
            $this->responder(false, [], 'datos_invalidos');
        }
        $nombre = $this->nombre_de($archivo);
        if (!$this->analisis_de($nombre)) {
            $this->responder(false, [], 'Este PDF no tiene datos analizados. Usa "Re-analizar".');
        }
        // OJO: WordPress aplica `add_magic_quotes()` a `$_POST`, asi que el
        // JSON llega con las comillas escapadas (`\"`). Sin `wp_unslash()` el
        // `json_decode` falla y el editor no podia guardar NADA (bug en vivo:
        // error `mockups_invalidos` al crear la primera vista). El arnes lo
        // reproduce: su stub de `wp_unslash` hace `stripslashes_deep`.
        $crudo = isset($_POST['mockups']) ? (string)wp_unslash($_POST['mockups']) : '';
        $decodificado = $crudo === '' ? [] : json_decode($crudo, true);
        if (!is_array($decodificado)) {
            $motivo = function_exists('json_last_error_msg') ? json_last_error_msg() : '?';
            $this->responder(false, [], 'No se pudo leer el contenido del editor (JSON invalido: ' . $motivo .'). Recarga la pagina.');
        }
        // Spec 011: el saneo vive en el motor (`PMU_Uploads::normalizar_mockups`)
        // y es el MISMO que aplica `guardar_config`. Aqui no se reimplementa
        // (si difirieran, el editor creeria que guardo algo que el motor
        // descarto) y no se pierde ninguna capa valida.
        $mockups = $this->pmu_uploads()->normalizar_mockups($decodificado);
        $ok = $this->pmu_uploads()->guardar_config($nombre, [
            'mockups' => $mockups,
            'preview_omisible' => !empty($_POST['preview_omisible']),
        ]);
        if (!$ok) {
            $this->responder(false, [], 'No se pudieron guardar los mockups.');
        }
        // Spec 036 (T014/D10) + D13 (2 planos): el editor manda el mockup APLANADO
        // como hasta 2 WebP por mockup (fondo + frente). Es DERIVADO y OPCIONAL:
        // si el editor no manda `aplanado_id`, no se tocan los bitmaps. Si lo
        // manda, es AUTORITATIVO (borra el plano que no llegue). Nunca hace
        // fallar el guardado de las capas.
        if (isset($_POST['aplanado_id'])) {
            $this->guardar_aplanados_mockup(
                $nombre,
                (string)$_POST['aplanado_id'],
                $_FILES['aplanado'] ?? null,
                $_FILES['frente'] ?? null
            );
        }
        $this->responder(true, ['mockups' => count($mockups)]);
    }

    /**
     * Guarda (o borra) los DOS planos aplanados de un mockup (spec 036, D13):
     * `pdfs/{nombre}/mockups/{id}.webp` (fondo) y `{id}-frente.webp` (frente).
     *
     * El editor es AUTORITATIVO: si llega el `id` pero NO un plano, su bitmap
     * viejo se BORRA (evita aplanados stale cuando el mockup deja de ser
     * aplaneable o pierde el marco de delante). Devuelve false —sin ruido— si
     * falta el id o el id no es ya su forma segura: el aplanado es un artefacto
     * derivado, no un requisito del guardado.
     */
    private function guardar_aplanados_mockup($nombre, $id, $fondo, $frente)
    {
        try {
            $id_seguro = $this->pmu_uploads()->nombre_seguro((string)$id, 'aplanado_mockup');
        } catch (\Throwable $e) {
            return false;
        }
        // El id viene del config YA saneado: si no es exactamente su forma segura,
        // se RECHAZA (nada de sanear a ciegas un `../` hacia un nombre valido).
        if ($id_seguro === '' || $id_seguro !== strtolower(trim((string)$id)) || !preg_match('/^[a-z0-9_-]+$/', $id_seguro)) {
            return false;
        }
        $dir = $this->pmu_uploads()->dir_mockups($nombre, true);
        if (!is_dir($dir)) {
            return false;
        }
        $this->guardar_plano_aplanado($dir, $id_seguro . '.webp', $fondo);
        $this->guardar_plano_aplanado($dir, $id_seguro . '-frente.webp', $frente);
        return true;
    }

    /**
     * Escribe un plano del aplanado si trae archivo valido; si no, BORRA el
     * bitmap viejo de ese plano (el editor es la autoridad de que ese plano ya
     * no existe). Nunca lanza.
     */
    private function guardar_plano_aplanado($dir, $nombreArchivo, $file)
    {
        $destino = $dir . DIRECTORY_SEPARATOR . $nombreArchivo;
        if (is_array($file) && ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            $bytes = @file_get_contents((string)($file['tmp_name'] ?? ''));
            if ($bytes !== false && $bytes !== '') {
                @file_put_contents($destino, $bytes);
                return;
            }
        }
        if (is_file($destino)) {
            @unlink($destino);
        }
    }

    /* ==================== Bonus por PDF 0..N (spec 018) ==================== */

    /**
     * Sube un archivo bonus del admin: pdfs/{nombre}/bonus/{archivo}.
     * Ambito de datos del producto (sin catalogo, igual que mockups/).
     * Allowlist de documentos: pdf/zip + imagenes.
     */
    public function handle_bonus_subir()
    {
        $this->seguridad('personalizador_pdf_bonus_subir');
        if (empty($_FILES['bonus']) || !is_array($_FILES['bonus'])
            || ($_FILES['bonus']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $this->responder(false, [], 'no_file');
        }
        $file = $_FILES['bonus'];
        $nombre = sanitize_file_name((string)$file['name']);
        if (!$this->pmu_uploads()->bonus_ext_valida($nombre)) {
            $this->responder(false, [], 'formato');
        }
        $dir = $this->pmu_uploads()->dir_bonus(true);
        $base = $this->pmu_uploads()->nombre_seguro(
            pathinfo($nombre, PATHINFO_FILENAME),
            'bonus_subir'
        );
        // Reemplazo (4.7.0): con `sobrescribir` se pisa el MISMO nombre para
        // que todas las referencias de todos los PDFs apunten al contenido
        // nuevo. Sin el, el nombre en conflicto gana sufijo -2, -3...
        // El destino tambien pasa la allowlist (nunca se escribe otro tipo).
        $sobrescribir = isset($_POST['sobrescribir']) ? basename((string)$_POST['sobrescribir']) : '';
        if (!$this->pmu_uploads()->bonus_ext_valida($sobrescribir)) {
            $sobrescribir = '';
        }
        $ext = (string)pathinfo($nombre, PATHINFO_EXTENSION);
        $destino = $dir . DIRECTORY_SEPARATOR . $base . '.' . $ext;
        if ($sobrescribir !== '' && $sobrescribir !== '.' && $sobrescribir !== '..') {
            $destino = $dir . DIRECTORY_SEPARATOR . $sobrescribir;
        } else {
            $k = 2;
            while (is_file($destino)) {
                $destino = $dir . DIRECTORY_SEPARATOR . $base . '-' . $k++ . '.' . $ext;
            }
        }
        // file_get_contents en vez de move_uploaded_file: el tmp de la subida
        // es legible en CLI (tests) y en WP; evita el chequeo is_uploaded_file.
        $bytes = @file_get_contents((string)$file['tmp_name']);
        if ($bytes === false || $bytes === '' || @file_put_contents($destino, $bytes) === false) {
            $this->responder(false, [], 'move');
        }
        $this->responder(true, [
            // Libreria global: [archivo => {url, titulo}] (repinta el modal).
            'bonus' => $this->pmu_uploads()->bonus_lista(),
            // El nombre REAL guardado: el cliente lo muestra/selecciona.
            'archivo' => basename($destino),
        ]);
    }

    /**
     * Borra un archivo de la libreria bonus (global). Borrado INTELIGENTE
     * (4.7.0): primero escanea `bonus_en_uso()`; si hay PDFs que lo usan y no
     * llego `confirmar=1`, responde con la lista (el modal avisa "en uso por
     * N PDFs") sin borrar nada. Con confirmacion, borra el archivo y limpia
     * las referencias de esos configs (los pedidos ya congelados no se tocan).
     */
    public function handle_bonus_borrar()
    {
        $this->seguridad('personalizador_pdf_bonus_borrar');
        $bonus = isset($_POST['bonus']) ? basename((string)$_POST['bonus']) : '';
        if ($bonus === '' || $bonus === '.' || $bonus === '..') {
            $this->responder(false, [], 'datos_invalidos');
        }
        $usos = array_keys($this->pmu_uploads()->bonus_en_uso($bonus));
        $confirmar = !empty($_POST['confirmar']);
        if ($usos && !$confirmar) {
            // Aun no se borra: el cliente decide tras ver el aviso.
            $this->responder(true, ['en_uso' => $usos, 'requiere_confirmacion' => 1, 'bonus' => $this->pmu_uploads()->bonus_lista()]);
        }
        try {
            $res = $this->pmu_uploads()->bonus_borrar($bonus, $confirmar ? $usos : []);
        } catch (\Throwable $e) {
            $this->responder(false, [], 'No se pudo borrar el archivo (¿fue borrado hace un momento?).');
        }
        $this->responder(true, [
            'bonus' => $this->pmu_uploads()->bonus_lista(),
            'borrado' => $bonus,
            'pdfs_limpios' => $res['pdfs'],
        ]);
    }

    /**
     * Guarda el TITULO POR DEFECTO de un archivo de la libreria
     * (bonus.json). Es dinamico: todos los PDFs cuyo bonus use ese archivo
     * con titulo vacio heredan el nuevo valor al congelarse el pedido.
     */
    public function handle_bonus_titulo()
    {
        $this->seguridad('personalizador_pdf_bonus_titulo');
        $archivo = isset($_POST['bonus']) ? basename((string)$_POST['bonus']) : '';
        if ($archivo === '' || $archivo === '.' || $archivo === '..'
            || !is_file($this->pmu_uploads()->ruta_bonus($archivo))) {
            $this->responder(false, [], 'datos_invalidos');
        }
        $titulo = isset($_POST['titulo']) ? (string)wp_unslash($_POST['titulo']) : '';
        $titulo = trim($titulo);
        try {
            $cat = $this->pmu_uploads()->bonus_catalogo_leer();
            if ($titulo === '') {
                unset($cat[$archivo]);
            } else {
                $cat[$archivo] = substr($titulo, 0, 80);
            }
            $this->pmu_uploads()->bonus_catalogo_guardar($cat);
        } catch (\Throwable $e) {
            $this->responder(false, [], 'No se pudo guardar el titulo (permisos en uploads/pmu/bonus/).');
        }
        $this->responder(true, ['bonus' => $this->pmu_uploads()->bonus_lista()]);
    }

    /**
     * Guarda SOLO la lista de bonus del PDF: endpoint propio
     * (action=personalizador_pdf_bonus). Nunca toca activo, productos,
     * campos, mockups ni mapeos: guardar_config parte del config vigente y
     * solo pisa la clave bonus. El saneo vive en el motor
     * (`PMU_Uploads::config_bonus`) y es el MISMO que aplica
     * `guardar_config` (si difirieran, la consola creeria que guardo algo
     * que el motor descarto).
     */
    public function handle_bonus_guardar()
    {
        $this->seguridad('personalizador_pdf_bonus');
        $archivo = isset($_POST['archivo']) ? sanitize_file_name($_POST['archivo']) : '';
        if (!$archivo || !is_file($this->ruta_pdf($archivo))) {
            $this->responder(false, [], 'datos_invalidos');
        }
        $nombre = $this->nombre_de($archivo);
        if (!$this->analisis_de($nombre)) {
            $this->responder(false, [], 'Este PDF no tiene datos analizados. Usa "Re-analizar".');
        }
        // OJO: WordPress aplica `add_magic_quotes()` a `$_POST`, asi que el
        // JSON llega con las comillas escapadas (`\"`). Sin `wp_unslash()` el
        // `json_decode` falla (bug en vivo `mockups_invalidos` con el editor).
        $crudo = isset($_POST['bonus']) ? (string)wp_unslash($_POST['bonus']) : '';
        $decodificado = $crudo === '' ? [] : json_decode($crudo, true);
        if (!is_array($decodificado)) {
            $motivo = function_exists('json_last_error_msg') ? json_last_error_msg() : '?';
            $this->responder(false, [], 'No se pudo leer la lista de bonus (JSON invalido: ' . $motivo . '). Recarga la pagina.');
        }
        $bonus = $this->pmu_uploads()->normalizar_bonus($decodificado);
        $ok = $this->pmu_uploads()->guardar_config($nombre, ['bonus' => $bonus]);
        if (!$ok) {
            $this->responder(false, [], 'No se pudieron guardar los bonus.');
        }
        $this->responder(true, ['bonus' => count($bonus)]);
    }


    /**
     * Aviso de cableado (spec 015 T010 / FR-008): el tipo del campo DECLARA para
     * que se usa su `valor`, y el cableado (`value` vs `settings`) tiene que
     * coincidir. Si un campo declarado `opciones` aparece en `value` de un
     * placeholder `texto`, su JSON serializado terminaria impreso como texto en
     * el PDF. Este aviso no bloquea (el PDF se guarda igual): solo deja constancia
     * del desajuste antes de procesar.
     *
     * @param array $placeholders Mapeos ya saneados (gid => [tipo,value,settings]).
     * @param array $tiposCampo   id => tipo (`campo_listar()` con bajas).
     * @return string[] Avisos legibles, vacio si todo cuadra.
     */
    public function avisos_cableado(array $placeholders, array $tiposCampo)
    {
        $avisos = [];
        foreach ($placeholders as $gid => $m) {
            if (!is_array($m)) {
                continue;
            }
            $tipoPh = isset($m['tipo']) ? (string) $m['tipo'] : 'texto';
            $porDestino = ['value' => [], 'settings' => []];
            foreach (['value', 'settings'] as $destino) {
                $txt = isset($m[$destino]) ? (string) $m[$destino] : '';
                if (!preg_match_all('/\[campo(\d+)\]/', $txt, $mm)) {
                    continue;
                }
                foreach ($mm[1] as $crudo) {
                    $cid = (int) $crudo;
                    if ($cid > 0 && !in_array($cid, $porDestino[$destino], true)) {
                        $porDestino[$destino][] = $cid;
                    }
                }
            }
            // `opciones` en `value` de un placeholder `texto`: su JSON
            // serializado (p. ej. `{"shadow":...}`) se imprimiria como texto.
            if ($tipoPh === 'texto') {
                foreach ($porDestino['value'] as $cid) {
                    $t = isset($tiposCampo[$cid]) ? (string) $tiposCampo[$cid] : '';
                    if ($t === 'opciones') {
                        $avisos[] = 'El campo ' . $cid . ' es tipo `opciones` pero aparece en '
                            . '`value` del hueco ' . $gid . '; si buscabas su estilo, va en `settings`.';
                    }
                }
            }
            // `texto`/`imagen` en `settings`: `settings` solo admite referencias
            // a campos `opciones` (FR-001). Cualquier otro tipo se ignora al fusionar.
            foreach ($porDestino['settings'] as $cid) {
                $t = isset($tiposCampo[$cid]) ? (string) $tiposCampo[$cid] : '';
                if ($t !== '' && $t !== 'opciones') {
                    $avisos[] = 'El campo ' . $cid . ' es tipo `' . $t . '` pero aparece en '
                        . '`settings` del hueco ' . $gid . '; solo los campos `opciones` se fusionan.';
                }
            }
        }
        return array_values(array_unique($avisos));
    }

    /** Guarda el config.json de un PDF (activo, productos, campos, mapeos). */
    public function handle_config_guardar()
    {
        $this->seguridad('personalizador_pdf_config');
        $archivo = isset($_POST['archivo']) ? sanitize_file_name($_POST['archivo']) : '';
        if (!$archivo || !is_file($this->ruta_pdf($archivo))) {
            $this->responder(false, [], 'datos_invalidos');
        }
        $nombre = $this->nombre_de($archivo);
        $analisis = $this->analisis_de($nombre);
        if (!$analisis) {
            $this->responder(false, [], 'Este PDF no tiene datos analizados. Usa "Re-analizar".');
        }
        $ids_dataset = [];
        foreach (($analisis['grupos'] ?? []) as $g) {
            $ids_dataset[$g['id']] = true;
        }
        $placeholders = [];
        $tipos = isset($_POST['placeholders']) && is_array($_POST['placeholders']) ? $_POST['placeholders'] : [];
        foreach ($tipos as $gid => $m) {
            $gid = strtoupper((string)$gid);
            if (!isset($ids_dataset[$gid]) || !is_array($m)) {
                continue;
            }
            $tipo = isset($m['tipo']) ? (string)$m['tipo'] : 'texto';
            if ($tipo !== 'texto' && $tipo !== 'imagen') {
                continue;
            }
            $placeholders[$gid] = [
                'tipo' => $tipo,
                'preset' => isset($m['preset']) ? sanitize_key((string)$m['preset']) : null,
                'value' => isset($m['value']) ? substr(trim((string)$m['value']), 0, 2000) : '',
                'settings' => isset($m['settings']) ? substr(trim((string)$m['settings']), 0, 4000) : '',
                'repetir' => !empty($m['repetir']),
            ];
        }
        // Envoltura representativa por grupo (v2): `envolturas[GID][forma]`.
        // Solo ids del dataset vigente; 0/ausente = la detectada.
        $envolturas = [];
        foreach ((array)($_POST['envolturas'] ?? []) as $gid => $m) {
            $gid = strtoupper((string)$gid);
            if (!isset($ids_dataset[$gid]) || !is_array($m)) {
                continue;
            }
            $k = (int)(isset($m['forma']) ? $m['forma'] : 0);
            if ($k > 0) {
                $envolturas[$gid] = ['forma' => $k];
            }
        }
        $campos_ids = [];
        foreach ((array)($_POST['campos_ids'] ?? []) as $c) {
            $c = (int)$c;
            if ($c > 0) {
                $campos_ids[] = $c;
            }
        }
        list($activos, ) = $this->campos_activos();
        $campos_ids = array_values(array_filter(array_unique($campos_ids), function ($c) use ($activos) {
            return isset($activos[$c]);
        }));
        $productos = [];
        $crudos = isset($_POST['productos']) ? $_POST['productos'] : (isset($_POST['productos_txt']) ? preg_split('/[\s,;]+/', (string)$_POST['productos_txt']) : []);
        if (function_exists('wc_get_product')) {
            foreach ((array)$crudos as $p) {
                $p = (int)$p;
                if ($p > 0 && wc_get_product($p)) {
                    $productos[] = $p;
                }
            }
            $productos = array_values(array_slice(array_unique($productos), 0, 100));
        }
        // Spec 019 (F2, ajuste): la guia del cargador ya NO se elige por campo: se
        // deduce del cableado del hueco (`campos_envoltura_deducida`). La clave
        // `campos_envoltura` deja de escribirse (el dato viejo se ignora; se borra
        // del formato en la spec 020).
        $config = [
            'activo' => !empty($_POST['activo']),
            'productos' => $productos,
            'campos_ids' => $campos_ids,
            'preview_omisible' => !empty($_POST['preview_omisible']),
            'placeholders' => $placeholders,
            'envolturas' => $envolturas,
            // Se LIMPIA: la guia se deduce del cableado y `guardar_config` hace
            // merge, asi que sin esta linea los overrides viejos sobreviven en disco.
            // La clave se elimina del formato en la spec 020.
            'campos_envoltura' => [],
        ];
        // Spec 005 (T004): "Configuracion tienda" por asociacion PDFxproducto.
        // Solo se toca `tienda` si la seccion viajo en el POST (marcador
        // `tienda_presente`) y siempre acotada a los productos vigentes (poda
        // de huerfanos). La validez NO se evalua aca (Const. III): el motor
        // valida su sintaxis al guardar y rechaza con causa.
        if (!empty($_POST['tienda_presente'])) {
            $config['tienda'] = $this->tienda_desde_post($productos);
        }
        // Vinculo canonico (constitution I): la ficha resuelve por el postmeta
        // `_pmu_pdf_slugs` del producto, NO por el espejo `config.json:productos[]`.
        // La consola solo escribia el espejo, asi que asociar un producto nunca
        // llegaba al panel (bug: "no veo los campos"). Se captura el espejo previo
        // ANTES de sobrescribirlo para saber a que productos quitarles este PDF.
        $previos = [];
        try {
            $previos = array_map('intval', (array)($this->pmu_uploads()->leer_config($nombre)['productos'] ?? []));
        } catch (\Throwable $e) {
            $previos = [];
        }
        $ok = false;
        try {
            $ok = $this->pmu_uploads()->guardar_config($nombre, $config);
        } catch (\Throwable $e) {
            $causa = $e->getMessage();
            $this->responder(false, [], $causa === 'motor:campos:script:invalido'
                ? 'Validez invalida: la expresion no puede usar document, el DOM ni DOMContentLoaded. No se guardo nada.'
                : 'No se pudo guardar la configuracion: ' . $causa);
        }
        if (!$ok) {
            $this->responder(false, [], 'No se pudo guardar la configuracion.');
        }
        // Sincroniza el postmeta canonico con lo que indico el admin. Nunca tumba
        // el guardado: un vinculo que no se pudo escribir es un aviso, no un error
        // (asi un producto Woo inexistente no rompe el resto de la configuracion).
        $avisosVinculo = [];
        try {
            $this->sincronizar_vinculo_canonico($nombre, $productos, $previos);
        } catch (\Throwable $e) {
            $avisosVinculo[] = 'No se pudo vincular el PDF con los productos: ' . $e->getMessage();
        }
        // FR-008: el tipo DECLARA, el cableado decide. Si un `opciones` cayo en
        // `value` o un `texto`/`imagen` en `settings`, se avisa con causa pero no
        // se bloquea: el admin puede estar probando algo a proposito.
        $avisosCable = [];
        try {
            $listaCampos = $this->pmu_uploads()->campo_listar(true);
            $tiposCampo = [];
            foreach ($listaCampos as $cid => $filaC) {
                $tiposCampo[(int)$cid] = isset($filaC['tipo']) ? (string) $filaC['tipo'] : '';
            }
            $avisosCable = $this->avisos_cableado($placeholders, $tiposCampo);
        } catch (\Throwable $e) {
            $avisosCable = [];
        }
        $this->responder(true, ['avisos_cableado' => $avisosCable, 'avisos_vinculo' => $avisosVinculo]);
    }

    /**
     * Arma la seccion `tienda{pid}` desde el POST (spec 005, T004): una entrada
     * por producto vigente del PDF (poda de huerfanos) y sin claves ajenas al
     * contrato. Los valores crudos los normaliza el motor (`config_tienda`).
     */
    private function tienda_desde_post(array $productos)
    {
        $crudos = isset($_POST['tienda']) && is_array($_POST['tienda']) ? $_POST['tienda'] : [];
        $tienda = [];
        foreach ($productos as $pid) {
            $pid = (int)$pid;
            $entrada = [];
            if (isset($crudos[(string)$pid]) && is_array($crudos[(string)$pid])) {
                $entrada = $crudos[(string)$pid];
            } elseif (isset($crudos[$pid]) && is_array($crudos[$pid])) {
                $entrada = $crudos[$pid];
            }
            $tienda[(string)$pid] = [
                'activo' => array_key_exists('activo', $entrada) ? $entrada['activo'] : true,
                'validez' => isset($entrada['validez']) && is_scalar($entrada['validez']) ? (string)$entrada['validez'] : '',
                'mensaje_html' => isset($entrada['mensaje_html']) && is_scalar($entrada['mensaje_html']) ? (string)$entrada['mensaje_html'] : '',
                'bloquear' => array_key_exists('bloquear', $entrada) ? $entrada['bloquear'] : false,
            ];
        }
        return $tienda;
    }

    /** Busca productos Woo para el autocompletado de Configuracion tienda (AJAX JSON). */
    public function handle_buscar_productos()
    {
        $this->seguridad('personalizador_pdf_buscar_productos');
        $term = isset($_REQUEST['q']) ? sanitize_text_field(wp_unslash($_REQUEST['q'])) : '';
        if (!function_exists('wc_get_products')) {
            wp_send_json_error('woocommerce_inactivo');
        }
        $args = [
            'status' => 'publish',
            'limit' => 20,
            'orderby' => 'title',
            'order' => 'ASC',
        ];
        if ($term !== '') {
            $args['s'] = $term;
        }
        $items = [];
        foreach ((array)wc_get_products($args) as $producto) {
            $items[] = [
                'id' => (int)$producto->get_id(),
                'titulo' => (string)$producto->get_name(),
            ];
        }
        wp_send_json_success($items);
    }

    /* ==================== Menu y assets ==================== */

    public function add_menu()
    {
        add_menu_page(
            'Personalizador PDF',
            'Personalizador PDF',
            'manage_options',
            'personalizador-pdf',
            [$this, 'render_page'],
            'dashicons-media-document',
            30
        );
    }

    public function enqueue_assets($hook)
    {
        if ($hook !== 'toplevel_page_personalizador-pdf') {
            return;
        }
        // Pestana activa: pdfs (default) | campos | textos | pedidos | test | ayuda
        // (misma whitelist que page.php).
        $tab = isset($_GET['tab']) ? sanitize_key((string)$_GET['tab']) : 'pdfs';
        if (!in_array($tab, ['pdfs', 'campos', 'textos', 'pedidos', 'test', 'ayuda'], true)) {
            $tab = 'pdfs';
        }
        wp_enqueue_style(
            'personalizador-pdf',
            PERSONALIZADOR_PDF_URL . 'assets/admin.css',
            [],
            PERSONALIZADOR_PDF_VERSION
        );
        // Spec 044: helpers Puros de receta (objetivo/delta) compartidos por el
        // cargador y el selector (antes estaban duplicados).
        wp_enqueue_script(
            'personalizador-pdf-receta-objetivo',
            PERSONALIZADOR_PDF_URL . 'assets/receta-objetivo.js',
            [],
            PERSONALIZADOR_PDF_VERSION,
            true
        );
        // El JS de la consola (modal, galeria wp.media) solo se usa en "PDFs";
        // El preview del campo usa el MISMO modulo que la ficha (spec 012, T011).
        wp_enqueue_script(
            'personalizador-pdf-campo-montar',
            PERSONALIZADOR_PDF_URL . 'assets/campo-montar.js',
            [],
            PERSONALIZADOR_PDF_VERSION,
            true
        );
        // El preview del campo usa el MISMO cargador que la ficha (T011b/FR-009), asi
        // que el componente tambien viaja en la consola (pestana Campos).
        wp_enqueue_script(
            'personalizador-pdf-cargador',
            PERSONALIZADOR_PDF_URL . 'assets/cargador-pmu.js',
            ['personalizador-pdf-visor', 'personalizador-pdf-receta-objetivo'],
            PERSONALIZADOR_PDF_VERSION,
            true
        );
        // Spec 016 (4.6.3): el preview del admin monta el cargador TAL CUAL lo
        // ve el comprador (boton "Cargar imagen" + selector real). selector-pmu
        // viaja tambien a la consola por eso (mismo handle que la ficha).
        // Spec 049: el visor compartido (PMUVisor) tambien en la consola (lo usa el
        // cargador del preview y la mini galeria).
        wp_enqueue_script(
            'personalizador-pdf-visor',
            PERSONALIZADOR_PDF_URL . 'assets/visor-pmu.js',
            [],
            PERSONALIZADOR_PDF_VERSION,
            true
        );
        wp_enqueue_script(
            'personalizador-pdf-selector',
            PERSONALIZADOR_PDF_URL . 'assets/selector-pmu.js',
            ['personalizador-pdf-receta-objetivo'],
            PERSONALIZADOR_PDF_VERSION,
            true
        );
        // pmu-core (admin.js: pmuPost/pmuAviso/pmuForm) tambien en "Campos",
        // "Pedidos" (solo el submit "Regenerar PDF") y "Test".
        if ($tab !== 'pdfs' && $tab !== 'campos' && $tab !== 'pedidos' && $tab !== 'test') {
            return;
        }
        if ($tab === 'campos' || $tab === 'pedidos' || $tab === 'test') {
            wp_enqueue_script(
                'personalizador-pdf',
                PERSONALIZADOR_PDF_URL . 'assets/admin.js',
                ['jquery'],
                PERSONALIZADOR_PDF_VERSION,
                true
            );
            $local = ['postUrl' => admin_url('admin-post.php'), 'nonceAccion' => []];
            if ($tab === 'campos') {
                $local['nonceAccion']['campo'] = wp_create_nonce('personalizador_pdf_campo');
            } elseif ($tab === 'pedidos') {
                $local['nonceAccion']['item_regenerar'] = wp_create_nonce('personalizador_pdf_item_regenerar');
            } else {
                $local['nonceAccion']['smoke'] = wp_create_nonce('personalizador_pdf_smoke');
                $local['nonceAccion']['ia_trabajo'] = wp_create_nonce('personalizador_pdf_ia_trabajo');
            }
            wp_localize_script('personalizador-pdf', 'PersonalizadorPDF', $local);
            return;
        }
        wp_enqueue_media();
        wp_enqueue_script(
            'miniaturas',
            PERSONALIZADOR_PDF_URL . 'assets/miniaturas.js',
            [],
            PERSONALIZADOR_PDF_VERSION,
            true
        );
        wp_enqueue_script(
            'personalizador-pdf',
            PERSONALIZADOR_PDF_URL . 'assets/admin.js',
            ['jquery', 'miniaturas'],
            PERSONALIZADOR_PDF_VERSION,
            true
        );
        // pmu-core: admin.js expone pmuPost/pmuAviso/pmuForm; mockups.js y la
        // pestana Campos lo reutilizan (sin duplicar fetch/FormData).
        if ($tab === 'pdfs') {
            // Nucleo de composicion del mockup (spec 011): lo consumen el
            // editor y la ficha, y es la UNICA funcion de render del sistema.
            wp_enqueue_script(
                'personalizador-pdf-pdfjs',
                PERSONALIZADOR_PDF_URL . 'assets/vendor/pdfjs/pdf.min.js',
                [],
                PERSONALIZADOR_PDF_VERSION,
                true
            );
            wp_enqueue_script(
                'personalizador-pdf-mockup-render',
                PERSONALIZADOR_PDF_URL . 'assets/mockup-render.js',
                [],
                PERSONALIZADOR_PDF_VERSION,
                true
            );
            wp_enqueue_script(
                'personalizador-pdf-mockup-geometria',
                PERSONALIZADOR_PDF_URL . 'assets/mockup-geometria.js',
                [],
                PERSONALIZADOR_PDF_VERSION,
                true
            );
            wp_enqueue_script(
                'personalizador-pdf-mockups',
                PERSONALIZADOR_PDF_URL . 'assets/mockups.js',
                ['jquery', 'personalizador-pdf', 'personalizador-pdf-pdfjs', 'personalizador-pdf-mockup-render',
                    'personalizador-pdf-mockup-geometria'],
                PERSONALIZADOR_PDF_VERSION,
                true
            );
        }
        wp_localize_script('personalizador-pdf', 'PersonalizadorPDF', [
            'existentes' => $this->pdfs_subidos(),
            'nonce' => wp_create_nonce('personalizador_pdf_nonce'),
            'version' => PERSONALIZADOR_PDF_VERSION,
            'renderCoreUrl' => PERSONALIZADOR_PDF_URL . 'modules/textmuy/render-core.html',
            'motorUrl' => admin_url('admin-post.php?action=pmu_uploads'),
            'motorNonce' => wp_create_nonce('pmu_uploads'),
            'pdfjsWorkerUrl' => PERSONALIZADOR_PDF_URL . 'assets/vendor/pdfjs/pdf.worker.min.js',
            'pdfjsCMapUrl' => PERSONALIZADOR_PDF_URL . 'assets/vendor/pdfjs/cmaps/',
            'pdfjsStandardFontDataUrl' => PERSONALIZADOR_PDF_URL . 'assets/vendor/pdfjs/standard_fonts/',
            'imagenesBase' => $this->base_imagenes_segura(),
            // Puente TextMuy completo (urls + nonces + inventarios): lo envia
            // assets/admin.js al iframe render-core.html (contrato AGENTS 2.1).
            'puente' => $this->puente_textmuy()['puente'],
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'postUrl' => admin_url('admin-post.php'),
            'nonceBuscar' => wp_create_nonce('personalizador_pdf_buscar_productos'),
            'nonceCampo' => wp_create_nonce('personalizador_pdf_campo'),
            // Spec 018 (T010): las 3 plantillas base viajan al navegador para el
            // boton "Cargar la plantilla de este tipo" del drawer (rellena
            // HTML/CSS/JS en el cliente: sin endpoint y sin duplicar la plantilla
            // en JS — la fuente sigue siendo `plantilla_campo()`).
            'plantillas' => [
                'texto' => $this->plantilla_campo('texto'),
                'imagen' => $this->plantilla_campo('imagen'),
                'opciones' => $this->plantilla_campo('opciones'),
            ],
            'nonceConfig' => wp_create_nonce('personalizador_pdf_config'),
            'nonceMockups' => wp_create_nonce('personalizador_pdf_mockups'),
            'nonceAccion' => [
                'subir_pdf' => wp_create_nonce('personalizador_pdf_subir_pdf'),
                'reanalizar' => wp_create_nonce('personalizador_pdf_reanalizar'),
                'borrar' => wp_create_nonce('personalizador_pdf_borrar'),
                // spec 032: reemplazo del PDF sin perder la personalizacion.
                'reemplazar_preparar' => wp_create_nonce('personalizador_pdf_reemplazar_preparar'),
                'reemplazar_confirmar' => wp_create_nonce('personalizador_pdf_reemplazar_confirmar'),
                'reemplazar_recuperar' => wp_create_nonce('personalizador_pdf_reemplazar_recuperar'),
                'subir_imagen' => wp_create_nonce('personalizador_pdf_subir_imagen'),
                'quitar_imagen' => wp_create_nonce('personalizador_pdf_quitar_imagen'),
                'procesar' => wp_create_nonce('personalizador_pdf_procesar'),
                'mockups' => wp_create_nonce('personalizador_pdf_mockups'),
                'mockup_subir' => wp_create_nonce('personalizador_pdf_mockup_subir'),
                'mockup_borrar' => wp_create_nonce('personalizador_pdf_mockup_borrar'),
                'bonus_subir' => wp_create_nonce('personalizador_pdf_bonus_subir'),
                'bonus_borrar' => wp_create_nonce('personalizador_pdf_bonus_borrar'),
                'bonus_titulo' => wp_create_nonce('personalizador_pdf_bonus_titulo'),
                'bonus' => wp_create_nonce('personalizador_pdf_bonus'),
                'item_regenerar' => wp_create_nonce('personalizador_pdf_item_regenerar'),
            ],
            // Editor de mockups (spec 004, T008): datos del PDF seleccionado.
            'mockups' => $this->mockups_para_editor(),
            // Spec 049: definicion de los campos del PDF (envoltura + grupo base)
            // para que el preview del grupo simule el cargador real del cliente.
            'camposDef' => $this->campos_definiciones_admin(),
            // Spec 049: catalogo de campos (id => fila v2 con `js`/`datos`) para
            // que el preview capture las RANURAS reales del campo asociado.
            'campos' => $this->pmu_uploads()->campo_listar(),
        ]);
    }

    /**
     * Datos para el editor de mockups (spec 004, T008): PDF seleccionado por
     * `?ec_pdf=` (o el primero) y sus datos de render. FUENTE UNICA: delega en
     * `datos_pdf_render()` (evita duplicar el armado de grupos/fotos/mockups).
     * Solo lectura; nunca tumba el enqueue.
     */
    /**
     * Definiciones de los campos del PDF para el preview del admin (spec 049):
     * id => {envoltura, grupo_gid, grupo_w, grupo_h} reutilizando `campos_panel`
     * (fuente unica). Solo lectura; nunca tumba el enqueue.
     */
    public function campos_definiciones_admin()
    {
        $out = [];
        try {
            $get = isset($_GET['ec_pdf']) ? sanitize_file_name(wp_unslash((string)$_GET['ec_pdf'])) : '';
            $pdfs = $this->pdfs_subidos();
            if ($get !== '' && in_array($get, $pdfs, true)) {
                $archivo = $get;
            } elseif ($pdfs) {
                $archivo = (string)reset($pdfs);
            } else {
                return $out;
            }
            $nombre = $this->nombre_de($archivo);
            $config = $this->config_de($nombre);
            $campos = [];
            foreach ((array)($config['campos_ids'] ?? []) as $cid) {
                $cid = (int)$cid;
                if ($cid > 0 && isset($this->pmu_uploads()->campo_listar()[$cid])) {
                    $campos[$cid] = $this->pmu_uploads()->campo_listar()[$cid];
                }
            }
            foreach ($this->campos_panel($campos) as $c) {
                $out[(int)$c['id']] = [
                    'envoltura' => $c['envoltura'],
                    'grupo_gid' => $c['grupo_gid'],
                    'grupo_w' => $c['grupo_w'],
                    'grupo_h' => $c['grupo_h'],
                ];
            }
        } catch (\Throwable $e) {
            // Sin datos: el preview cae a la ranura del grupo.
        }
        return $out;
    }

    public function mockups_para_editor()
    {
        $vacio = ['pdf' => '', 'grupos' => [], 'fotos' => [], 'mockups' => [], 'preview_omisible' => false,
            'imagenes' => [], 'envolturas' => ['disponible' => false, 'formas' => [], 'defecto' => [], 'usos' => [], 'excepciones' => []]];
        try {
            $get = isset($_GET['ec_pdf']) ? sanitize_file_name(wp_unslash((string)$_GET['ec_pdf'])) : '';
            $pdfs = $this->pdfs_subidos();
            if ($get !== '' && in_array($get, $pdfs, true)) {
                $archivo = $get;
            } elseif ($pdfs) {
                $archivo = (string)reset($pdfs);
            } else {
                return $vacio;
            }
            $datos = $this->datos_pdf_render($this->nombre_de($archivo));
            if (empty($datos['pdf'])) {
                return $vacio;
            }
            // Compatibilidad del editor: `default` = tipo mapeado ('' sin mapeo).
            foreach ($datos['grupos'] as $i => $g) {
                $datos['grupos'][$i]['default'] = $g['value'] !== '' || $g['preset'] !== '' ? $g['tipo'] : '';
            }
            return $datos;
        } catch (\Throwable $e) {
            return $vacio;
        }
    }

    /** URL base de imagenes del editor (vacia si el motor falla; nunca tumba el enqueue). */
    private function base_imagenes_segura()
    {
        try {
            return $this->pmu_uploads()->url_ambito('img');
        } catch (\Throwable $e) {
            return '';
        }
    }


    /**
     * Puente plugin <-> TextMuy (contrato textmuy-bridge, AGENTS 2.1): urls +
     * nonces + inventarios construidos desde el motor unico PMU_Uploads. UNICA
     * fuente de verdad: la consume la pestana "Estilos de Texto" (editor
     * completo) y el render-core off-screen (assets/admin.js). Nunca lanza:
     * si listar_todo() falla, el puente sale con inventarios vacios y el
     * aviso con la causa.
     */
    public function puente_textmuy()
    {
        $recursos = ['presets' => [], 'imagenes' => [], 'fuentes' => []];
        $aviso = '';
        try {
            $recursos = $this->pmu_uploads()->listar_todo();
        } catch (\Throwable $e) {
            // Fallo del inventario inicial (catalogo invalido, permisos, etc.):
            // causa visible en la pestana; el editor se recibe vacio y se niega a operar.
            $aviso = $e->getMessage();
        }
        $pmu_uploads = $this->pmu_uploads();
        return [
            'puente' => [
                'urls' => [
                    'motor' => admin_url('admin-post.php?action=pmu_uploads'),
                    // Script del motor de miniaturas y sprites para inyectar en el iframe
                    'miniaturas' => PERSONALIZADOR_PDF_URL . 'assets/miniaturas.js',
                    // Lectura de presets (.txm), imagenes y fuentes: bases de uploads.
                    'presetsBase' => $pmu_uploads->url_ambito('tm-presets'),
                    'fuentesBase' => $pmu_uploads->url_ambito('fonts'),
                    'imagenesBase' => $pmu_uploads->url_ambito('img'),
                ],
                'nonces' => [
                    'motor' => wp_create_nonce('pmu_uploads'),
                ],
                'presets' => is_array($recursos['presets'] ?? null) ? $recursos['presets'] : [],
                'imagenes' => is_array($recursos['imagenes'] ?? null) ? $recursos['imagenes'] : [],
                'fuentes' => is_array($recursos['fuentes'] ?? null) ? $recursos['fuentes'] : [],
            ],
            'aviso' => $aviso,
        ];
    }
    public function render_page()
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        // US1: la consola nunca puede mostrar la pagina de error critico:
        // cualquier fallo del motor se muestra como aviso con su causa (FR-003).
        try {
            include PERSONALIZADOR_PDF_PATH . 'admin/page.php';
        } catch (\Throwable $e) {
            echo '<div class="wrap"><div class="notice notice-error"><p>'
                . '<strong>Personalizador PDF:</strong> '
                . esc_html($e->getMessage())
                . '</p></div></div>';
        }
    }

    /* ==================== Utilidades comunes ==================== */

    /** Verifica permisos y nonce de una accion; responde JSON si falla. */
    private function seguridad($accion)
    {
        if (!current_user_can('manage_options')) {
            $this->fallar_seguridad();
        }
        $nonce = (string)($_REQUEST['_wpnonce'] ?? '');
        if (wp_verify_nonce($nonce, $accion)) {
            return;
        }
        $this->fallar_seguridad();
    }

    /**
     * Seguridad del tunel IA: acepta al ADMIN (nonce de admin + manage_options) o
     * al COMPRADOR (nonce `pmu_ia` de la ficha). No se expone nada sin nonce valido.
     *
     * @return never wp_send_json_error() termina la peticion.
     */
    private function seguridad_ia($accion)
    {
        $nonce = (string)($_REQUEST['_wpnonce'] ?? '');
        if (current_user_can('manage_options') && wp_verify_nonce($nonce, $accion)) {
            return;
        }
        if (wp_verify_nonce($nonce, 'pmu_ia')) {
            return;
        }
        $this->fallar_seguridad();
    }

    /**
     * Disponibilidad del Servicio IA de la PC para el comprador (mostrar/ocultar
     * el boton "Relleno IA"). No bloquea la compra: solo informa.
     */
    public function handle_ia_estado_comprador()
    {
        $nonce = (string)($_REQUEST['_wpnonce'] ?? '');
        if (!wp_verify_nonce($nonce, 'pmu_ia')) {
            wp_send_json_error('motor:nonce:invalido');
        }
        $config = $this->ia_config();
        if ($config['token'] === '') {
            wp_send_json_success(['disponible' => false]);
        }
        $clave = 'pmu_ia_health_' . md5($config['url']);
        $cache = get_transient($clave);
        if (is_array($cache) && array_key_exists('disponible', $cache)) {
            wp_send_json_success($cache);
        }
        $respuesta = wp_remote_get($config['url'] . '/health', [
            'timeout' => 5,
            'redirection' => 0,
            'headers' => [
                'Accept' => 'application/json',
                'X-PMU-Token' => $config['token'],
            ],
            'limit_response_size' => 16384,
        ]);
        $ok = !is_wp_error($respuesta)
            && (int)wp_remote_retrieve_response_code($respuesta) === 200;
        $res = ['disponible' => $ok];
        set_transient($clave, $res, 45);
        wp_send_json_success($res);
    }

    /**
     * Fallo de seguridad: siempre JSON accionable (nunca pagina en blanco).
     *
     * @return never wp_send_json_error() termina la peticion.
     */
    private function fallar_seguridad()
    {
        wp_send_json_error('Permiso denegado o sesion vencida. Recarga la pagina y reintenta.');
    }

    /**
     * Respuesta unica de los handlers admin: JSON (via pmuPost del JS).
     * Unica via de respuesta de la consola: no hay fallback por redirect.
     *
     * @return never wp_send_json_success/error() terminan la peticion; por eso
     *               el codigo posterior a un catch que llama a responder()
     *               siempre ve las variables del try ya asignadas.
     */
    private function responder($ok, array $args = [], $mensaje_error = '')
    {
        if ($ok) {
            wp_send_json_success($args);
        }
        wp_send_json_error($mensaje_error !== '' ? $mensaje_error : 'Error desconocido');
    }

    /**
     * Analiza un PDF ya guardado y guarda el dataset. Devuelve el resumen.
     * Sin PNGs de placeholder: se generan al vuelo (FR-009, research D3).
     * Preserva la personalizacion (default/value/preset/config) de los grupos
     * cuyo id sigue existiendo (research D8, T019) e informa en el resumen
     * los grupos que la perdieron por desaparecer del analisis.
     */
    /**
     * Regenera el dataset del producto y lo guarda. `$mapaExterno` (spec 032): el
     * mapa que el admin ACEPTO en el modal de reemplazo; sin el, el remapeo usa solo
     * los ids que sobreviven (comportamiento del Re-analizar).
     */
    private function analizar_y_guardar($archivo, $mapaExterno = null)
    {
        $ruta = $this->ruta_pdf($archivo);
        $nombre = $this->nombre_de($archivo);
        $pdf = new \ExtractCorel\Engine\Pdf((string)file_get_contents($ruta));
        $pdf->load();
        $detector = new Detector($pdf);
        $resultado = $detector->analizarPdf();
        $grupos = $resultado['grupos'];
        if (!$grupos) {
            throw new \RuntimeException(
                'No se detectaron placeholders. Asegurate de exportar desde Corel con rectangulos 100% transparentes.'
            );
        }
        // Plan 008: el analisis (geometria) va a analisis.json (inmutable);
        // la config editable se preserva por id y nunca se pisa.
        $motor = $this->pmu_uploads();
        $analisis_previo = $this->analisis_de($nombre);
        $ids_previos = [];
        foreach ((array)($analisis_previo['grupos'] ?? []) as $pg) {
            if (isset($pg['id'])) {
                $ids_previos[$pg['id']] = true;
            }
        }
        $config_previa = $this->config_de($nombre);
        $analisis = Metadata::generarAnalisis($nombre, $grupos, 200);
        Metadata::guardar($analisis, $motor->ruta_analisis($nombre));
        // Envolturas (PowerClip): archivo DERIVADO aparte (nunca en
        // analisis.json, que vuelve a su formato original). El editor lo pide
        // bajo demanda (op=envoltura) y la ficha recibe solo las usadas.
        // Grupos vacios = "analizado sin envolturas" (distingue de ausente).
        $envolturas = Metadata::generarEnvolturas($nombre, $grupos);
        Metadata::guardar($envolturas, $motor->ruta_envolturas($nombre));
        // Poda de mapeos huerfanos: placeholders de ids que ya no existen.
        $ids_nuevos = [];
        foreach ($grupos as $g) {
            $ids_nuevos[$g['id']] = true;
        }
        // spec 032 (T006): el REMAPEO compartido (envolturas{gid} y refs de capa)
        // corre tambien al re-analizar. Es el mismo PDF: no hay sugerencias, solo
        // los ids que sobreviven; los que desaparecen se podan mas abajo.
        $mapaReemplazo = is_array($mapaExterno) ? $mapaExterno : ['iguales' => [], 'sugeridos' => []];
        if (!is_array($mapaExterno)) {
            foreach ($ids_nuevos as $idN => $_) {
                if (isset($ids_previos[$idN])) {
                    $mapaReemplazo['iguales'][$idN] = (string)$idN;
                }
            }
        }
        $remapeo = Metadata::remapearConfig($config_previa, $mapaReemplazo, $grupos, $envolturas);
        $config_previa = $remapeo['config'];
        $mapa = isset($config_previa['placeholders']) && is_array($config_previa['placeholders'])
            ? $config_previa['placeholders'] : [];
        $perdidos = [];
        foreach ($mapa as $id => $m) {
            $tiene = isset($m['value']) && (string)$m['value'] !== ''
                || isset($m['preset']) && (string)$m['preset'] !== ''
                || isset($m['settings']) && (string)$m['settings'] !== '';
            if ($tiene && !isset($ids_nuevos[$id])) {
                $perdidos[] = $id;
                unset($mapa[$id]);
            }
        }
        $config_previa['placeholders'] = $mapa;
        $motor->guardar_config($nombre, $config_previa);
        // Personalizacion preservada vs perdida: comparar ids previo/nuevo
        // (el analisis ya se regenero; la config con mapeos vigentes se guardo).
        $resumen = [
            'nombre_pdf' => $nombre,
            'archivo' => $archivo,
            'total_paginas' => (int)$resultado['total_paginas'],
            'total_grupos' => count($grupos),
            'total_instancias' => array_sum(array_map(function ($g) {
                return (int)$g['cont'];
            }, $grupos)),
        ];
        if ($perdidos) {
            $resumen['personalizacion_perdida'] = $perdidos;
        }
        // spec 032: lo que el remapeo dejo pendiente o corrigio (informativo).
        if (!empty($remapeo['avisos'])) {
            $resumen['remapeo_avisos'] = $remapeo['avisos'];
        }
        if (!empty($remapeo['refs_sin_destino'])) {
            $resumen['refs_sin_destino'] = $remapeo['refs_sin_destino'];
        }
        return $resumen;
    }
    /* ==================== Handlers: imagenes por grupo ==================== */

    /** id de grupo valido: color hex de 6 sin '#' (plan 008: analisis/config). */
    private function id_valido($id)
    {
        return is_string($id) && preg_match('/^[0-9A-F]{6}$/', $id) === 1;
    }

    /** Normaliza el id recibido (POST/GET): mayusculas y valido, o ''. */
    private function id_recibido($fuente, $clave = 'id')
    {
        $v = isset($fuente[$clave]) ? strtoupper(trim((string)$fuente[$clave])) : '';
        return $this->id_valido($v) ? $v : '';
    }

    /** Extension de imagen permitida (o null). */
    private function extension_imagen($nombre_archivo)
    {
        $ext = strtolower(pathinfo($nombre_archivo, PATHINFO_EXTENSION));
        return in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'webp'], true) ? $ext : null;
    }

    /**
     * Sube (o toma de la galeria) una imagen real para un grupo (color hex)
     * de un PDF. Fuente unica: adjunto de la biblioteca (attachment_id, el
     * servidor copia el archivo original) o subida directa ($_FILES).
     */
    public function handle_subir_imagen()
    {
        $this->seguridad('personalizador_pdf_subir_imagen');
        $archivo = isset($_POST['archivo']) ? sanitize_file_name($_POST['archivo']) : '';
        $gid = $this->id_recibido($_POST);
        if (!$archivo || !is_file($this->ruta_pdf($archivo)) || $gid === '') {
            $this->responder(false, [], 'datos_invalidos');
        }
        $attachment_id = isset($_POST['attachment_id']) ? (int)$_POST['attachment_id'] : 0;
        if ($attachment_id > 0) {
            $ruta = get_attached_file($attachment_id);
            if (!$ruta || !is_file($ruta)) {
                $this->responder(false, [], 'La imagen de la galeria no esta disponible.');
            }
            $origen = $ruta;
            $origen_nombre = $ruta;
        } else {
            if (empty($_FILES['imagen']) || ($_FILES['imagen']['error'] ?? 1) !== UPLOAD_ERR_OK) {
                $this->responder(false, [], 'No se recibio ninguna imagen (o el servidor rechazo la subida).');
            }
            $origen = $_FILES['imagen']['tmp_name'];
            $origen_nombre = $_FILES['imagen']['name'];
        }
        $ext = $this->extension_imagen($origen_nombre);
        if (!$ext) {
            $this->responder(false, [], 'Formato de imagen no permitido (usa PNG, JPG, GIF o WebP).');
        }
        try {
            $this->guardar_imagen($archivo, $gid, $origen, $ext);
        } catch (\Throwable $e) {
            $this->responder(false, [], $e->getMessage());
        }
        $this->responder(true, ['id' => $gid, 'ext' => $ext, 'ec_pdf' => $archivo]);
    }

    /** Quita la imagen asignada a un grupo. */
    public function handle_quitar_imagen()
    {
        $this->seguridad('personalizador_pdf_quitar_imagen');
        $archivo = isset($_POST['archivo']) ? sanitize_file_name($_POST['archivo']) : '';
        $gid = $this->id_recibido($_POST);
        if (!$archivo || $gid === '') {
            $this->responder(false, [], 'datos_invalidos');
        }
        $this->quitar_imagen($archivo, $gid);
        $this->responder(true, ['id' => $gid, 'ec_pdf' => $archivo]);
    }

    /** Guarda la imagen del grupo con extension normalizada (unico archivo por id). */
    private function guardar_imagen($archivo, $gid, $origen, $ext)
    {
        $nombre = $this->nombre_de($archivo);
        $dir = $this->dir_muestras($nombre);
        // Un solo archivo por id: quitar variantes con otras extensiones.
        foreach ((array)glob($dir . DIRECTORY_SEPARATOR . $gid . '.*') as $vieja) {
            @unlink($vieja);
        }
        @unlink($dir . DIRECTORY_SEPARATOR . 'thumbs' . DIRECTORY_SEPARATOR . $gid . '.webp'); // miniatura legada
        $this->miniatura_grupo_textmuy_unlink($nombre, $gid); // nueva miniatura ThumbEngine (pmu/img/)
        if (!@copy($origen, $dir . DIRECTORY_SEPARATOR . $gid . '.' . $ext)) {
            throw new \RuntimeException('No se pudo guardar la imagen (permisos de ' . $dir . ').');
        }
    }

    /** Guarda una variante por instancia del grupo ({gid}-{n}.ext); aditivo (spec 049). */
    private function guardar_imagen_indice($archivo, $gid, $indice, $origen, $ext)
    {
        $nombre = $this->nombre_de($archivo);
        $dir = $this->dir_muestras($nombre);
        $dest = $dir . DIRECTORY_SEPARATOR . $gid . '-' . (int)$indice . '.' . $ext;
        if (!@copy($origen, $dest)) {
            throw new \RuntimeException('No se pudo guardar la imagen por instancia (permisos de ' . $dir . ').');
        }
    }

    /** Elimina la imagen del grupo si existe. */
    private function quitar_imagen($archivo, $gid)
    {
        $dir = $this->dir_muestras($this->nombre_de($archivo));
        foreach ((array)glob($dir . DIRECTORY_SEPARATOR . $gid . '.*') as $vieja) {
            @unlink($vieja);
        }
        foreach ((array)glob($dir . DIRECTORY_SEPARATOR . $gid . '-*.*') as $vieja) {
            @unlink($vieja);
        }
        @unlink($dir . DIRECTORY_SEPARATOR . 'thumbs' . DIRECTORY_SEPARATOR . $gid . '.webp'); // miniatura legada
        $this->miniatura_grupo_textmuy_unlink($this->nombre_de($archivo), $gid);
    }

    /** Borra la miniatura ThumbEngine de un grupo de PDF (pmu/img/{pdf}-{id}.webp). */
    private function miniatura_grupo_textmuy_unlink($pdf, $gid)
    {
        $dir = $this->pmu_uploads()->dir_ambito('img');
        @unlink($dir . DIRECTORY_SEPARATOR . strtolower($pdf . '-' . $gid) . '.webp');
    }

    /* ==================== Textos estilizados por grupo (puente TextMuy) ==================== */

    /**
     * Nombres de los presets del administrador (uploads/pmu/tm-presets/*.txm
     * vigentes segun el catalogo). Desde 4.0.0 NO hay presets base versionados:
     * todo preset vive en uploads (creado desde el editor "Estilos de Texto").
     */
    private function presets_base()
    {
        return $this->pmu_uploads()->presets_nombres();
    }

    /** Limita el texto a N caracteres sin depender de la extension mbstring. */
    private function limitar_texto($texto, $max = 300)
    {
        if (function_exists('mb_substr')) {
            return mb_substr($texto, 0, $max);
        }
        if (strlen($texto) <= $max) {
            return $texto;
        }
        // Fallback sin mbstring: recorte por bytes evitando partir una
        // secuencia UTF-8 por la mitad.
        $cortado = substr($texto, 0, $max);
        $cortado = preg_replace('/[\x80-\xBF]{1,3}$/', '', $cortado);
        if ($cortado !== '' && (ord(substr($cortado, -1)) & 0xC0) === 0xC0) {
            $cortado = substr($cortado, 0, -1);
        }
        return $cortado;
    }

    /* ==================== Recursos TextMuy (presets .txm + imagenes) ==================== */

    /* Ubicacion unica y definitiva de los recursos del editor:
     * wp-content/uploads/pmu/{fonts,img,tm-presets}/ (ver AGENTS.md seccion 5).
     * El plugin queda de solo lectura y se actualiza (ZIP o git pull) sin
     * preservar archivos; presets, imagenes y fuentes son datos de usuario. */

    /** Indica si el modulo integrado TextMuy esta presente (modules/textmuy/index.html). */
    public function modulo_textmuy_disponible()
    {
        return is_file(PERSONALIZADOR_PDF_PATH . 'modules' . DIRECTORY_SEPARATOR . 'textmuy' . DIRECTORY_SEPARATOR . 'index.html');
    }

    /* ==================== Handlers: PDFs ==================== */

    /** Sube un PDF, resuelve conflictos de nombre y genera el dataset. */
    public function handle_subir_pdf()
    {
        $this->seguridad('personalizador_pdf_subir_pdf');
        if (empty($_FILES['pdf']) || !is_array($_FILES['pdf'])) {
            $this->responder(false, [], 'no_file');
        }
        $file = $_FILES['pdf'];
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $this->responder(false, [], 'upload');
        }
        $archivo = sanitize_file_name($file['name']);
        if (strtolower(pathinfo($archivo, PATHINFO_EXTENSION)) !== 'pdf') {
            $this->responder(false, [], 'tipo');
        }
        $modo = isset($_POST['modo']) ? $_POST['modo'] : '';
        $existe = is_file($this->ruta_pdf($archivo));
        if ($existe && $modo === 'sobrescribir') {
            // spec 032 (D10/T027): reemplazar NUNCA borra los datos del producto.
            // El camino destructivo (borrar la carpeta ANTES de mover) se retiro:
            // la consola usa el flujo de reemplazo, que respalda y conserva.
            $this->responder(false, [], 'Este PDF ya existe: usa "Reemplazar archivo"'
                . ' para actualizarlo sin perder la personalizacion.');
        }
        if ($existe) {
            if ($modo === 'renombrar') {
                $archivo = $this->nombre_disponible($archivo);
            } else {
                // Sin decision: el JS abre su modal de conflicto de nombre.
                wp_send_json_error('nombre_existente:' . $archivo);
            }
        }
        try {
            $this->dir_producto($this->nombre_de($archivo));
        } catch (\Throwable $e) {
            $this->responder(false, [], $e->getMessage());
        }
        if (!@move_uploaded_file($file['tmp_name'], $this->ruta_pdf($archivo))) {
            $this->responder(false, [], 'move');
        }
        try {
            $resumen = $this->analizar_y_guardar($archivo);
        } catch (\Throwable $e) {
            @unlink($this->ruta_pdf($archivo));
            $this->responder(false, [], $e->getMessage());
        }
        $this->responder(true, [
            'ec_pdf' => $archivo,
            'grupos' => $resumen['total_grupos'],
            'instancias' => $resumen['total_instancias'],
        ]);
    }

    /** Re-analiza un PDF ya subido y regenera su dataset (T019). */
    public function handle_reanalizar()
    {
        $this->seguridad('personalizador_pdf_reanalizar');
        $archivo = isset($_POST['archivo']) ? sanitize_file_name($_POST['archivo']) : '';
        if (!$archivo || !is_file($this->ruta_pdf($archivo))) {
            $this->responder(false, [], 'pdf_inexistente');
        }
        try {
            $resumen = $this->analizar_y_guardar($archivo);
        } catch (\Throwable $e) {
            $this->responder(false, [], $e->getMessage());
        }
        $args = ['ec_pdf' => $archivo];
        if (!empty($resumen['personalizacion_perdida'])) {
            // Grupos con personalizacion que desaparecieron del analisis (T019).
            $args['ec_perdidos'] = implode(',', $resumen['personalizacion_perdida']);
        }
        if (!empty($resumen['remapeo_avisos'])) {
            // spec 032: envolturas revalidadas y refs ajustados por el remapeo.
            $args['ec_avisos'] = implode('; ', $resumen['remapeo_avisos']);
        }
        $this->responder(true, $args);
    }

    /* ==================== Handlers: reemplazo del PDF (spec 032) ==================== */

    /**
     * Analisis crudo de un PDF en una RUTA arbitraria (spec 032, T009): los grupos
     * con sus `dev_bbox` (los necesita el mapa) y el box de CADA pagina (para
     * normalizar en `mapaDeReemplazo`). Es el camino de `op=mockup_pagina`
     * (`class-pmu-uploads.php:144-197`), pero para todas las paginas y sin filtro.
     */
    private function analizar_pdf_de_ruta($ruta)
    {
        $bytes = @file_get_contents($ruta);
        if (!is_string($bytes) || $bytes === '') {
            throw new \RuntimeException('No se pudo leer el PDF.');
        }
        $pdf = new \ExtractCorel\Engine\Pdf($bytes);
        $pdf->load();
        $paginas = $pdf->getPages();
        $boxes = [];
        foreach ($paginas as $indice => $pagina) {
            $boxes[$indice] = array_map('floatval', (array)$pdf->pageBox($pagina));
        }
        $grupos = (new Detector($pdf))->analizarPdf()['grupos'];
        return ['grupos' => $grupos, 'boxes' => $boxes, 'total_paginas' => count($paginas)];
    }

    /** Borra los staging previos del producto, salvo el respaldo y el `{ts}` dado (C-2/R8). */
    private function limpiar_staging_reemplazo($nombre, $conservar)
    {
        $motor = $this->pmu_uploads();
        $raiz = $motor->dir_reemplazo($nombre, '');
        $ultimo = $motor->ultimo_reemplazo($nombre);
        foreach ((array)glob($raiz . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) as $dir) {
            $ts = basename($dir);
            if ($ts === $conservar || ($ultimo !== null && $ts === $ultimo)) {
                continue;
            }
            $this->borrar_arbol($dir);
        }
    }

    /**
     * Reemplazo, paso 1 (spec 032, T009): sube el PDF NUEVO a staging, lo analiza
     * (junto con el vigente) y devuelve el MAPA viejo->nuevo. **No toca el
     * producto**: si el analisis falla, no quedo nada.
     */
    public function handle_reemplazar_preparar()
    {
        $this->seguridad('personalizador_pdf_reemplazar_preparar');
        if (empty($_FILES['pdf']) || !is_array($_FILES['pdf'])) {
            $this->responder(false, [], 'no_file');
        }
        $file = $_FILES['pdf'];
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $this->responder(false, [], 'upload');
        }
        $nuevo = sanitize_file_name($file['name']);
        if (strtolower(pathinfo($nuevo, PATHINFO_EXTENSION)) !== 'pdf') {
            $this->responder(false, [], 'tipo');
        }
        $archivo = isset($_POST['archivo']) ? sanitize_file_name($_POST['archivo']) : '';
        if (!$archivo || !is_file($this->ruta_pdf($archivo))) {
            $this->responder(false, [], 'pdf_inexistente');
        }
        $nombre = $this->nombre_de($archivo);
        $motor = $this->pmu_uploads();
        $ts = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(2));
        $dir = '';
        try {
            $dir = $motor->dir_reemplazo($nombre, $ts, true);
            $dirNuevo = $dir . DIRECTORY_SEPARATOR . 'nuevo';
            wp_mkdir_p($dirNuevo);
            if (!@move_uploaded_file($file['tmp_name'], $dirNuevo . DIRECTORY_SEPARATOR . $archivo)) {
                throw new \RuntimeException('No se pudo guardar el PDF subido.');
            }
            $aNuevo = $this->analizar_pdf_de_ruta($dirNuevo . DIRECTORY_SEPARATOR . $archivo);
            if (empty($aNuevo['grupos'])) {
                throw new \RuntimeException('No se detectaron placeholders. Asegurate de exportar'
                    . ' desde Corel con rectangulos 100% transparentes.');
            }
            // Los JSON nuevos quedan LISTOS en el staging: el swap (T012) los mueve.
            Metadata::guardar(
                Metadata::generarAnalisis($nombre, $aNuevo['grupos'], 200),
                $dirNuevo . DIRECTORY_SEPARATOR . Metadata::ARCHIVO_ANALISIS
            );
            Metadata::guardar(
                Metadata::generarEnvolturas($nombre, $aNuevo['grupos']),
                $dirNuevo . DIRECTORY_SEPARATOR . 'envolturas.json'
            );
            $aViejo = $this->analizar_pdf_de_ruta($this->ruta_pdf($archivo));
            $mapa = Metadata::mapaDeReemplazo(
                $aViejo['grupos'],
                $aNuevo['grupos'],
                $aNuevo['boxes'],
                $this->config_de($nombre)
            );
            $this->limpiar_staging_reemplazo($nombre, $ts);
            $this->responder(true, ['ts' => $ts, 'archivo' => $archivo, 'mapa' => $mapa]);
        } catch (\Throwable $e) {
            if ($dir !== '') {
                $this->borrar_arbol($dir); // staging a medias: el producto quedo intacto
            }
            $this->responder(false, [], $e->getMessage());
        }
    }

    /**
     * Lee y **revalida** los pares que el admin acepto (C-7/INV-1): el cliente no
     * manda la verdad. Devuelve el mapa para `analizar_y_guardar` + los avisos.
     */
    private function pares_de_reemplazo($nombre, $dirNuevo)
    {
        $previos = [];
        foreach ((array)($this->analisis_de($nombre)['grupos'] ?? []) as $g) {
            if (isset($g['id'])) {
                $previos[strtoupper((string)$g['id'])] = true;
            }
        }
        $staging = json_decode((string)@file_get_contents(
            $dirNuevo . DIRECTORY_SEPARATOR . 'analisis.json'
        ), true);
        $nuevos = [];
        foreach ((array)($staging['grupos'] ?? []) as $g) {
            if (isset($g['id'])) {
                $nuevos[strtoupper((string)$g['id'])] = true;
            }
        }
        $crudo = isset($_POST['pares']) ? wp_unslash($_POST['pares']) : '';
        $lista = is_string($crudo) ? json_decode($crudo, true) : (is_array($crudo) ? $crudo : []);
        $avisos = [];
        $mapa = ['iguales' => [], 'sugeridos' => []];
        $tomados = [];
        foreach ((array)$lista as $p) {
            $de = isset($p['de']) ? strtoupper(trim((string)$p['de'])) : '';
            $a = isset($p['a']) ? strtoupper(trim((string)$p['a'])) : '';
            if ($de === '' || $a === '') {
                continue;
            }
            if (!isset($previos[$de]) || !isset($nuevos[$a])) {
                $avisos[] = 'Se ignoro el par ' . $de . ' -> ' . $a . ' (grupo inexistente)';
                continue;
            }
            if (isset($tomados[$a])) {
                $avisos[] = 'Se ignoro el par ' . $de . ' -> ' . $a . ' (destino ya usado)';
                continue;
            }
            $tomados[$a] = true;
            if ($de === $a) {
                $mapa['iguales'][$de] = $a;
                continue;
            }
            $mapa['sugeridos'][] = ['de' => $de, 'a' => $a];
        }
        return ['mapa' => $mapa, 'avisos' => $avisos];
    }

    /** Copia el estado actual del producto al respaldo `{ts}/anterior/` (C-5). */
    private function respaldar_producto($nombre, $archivo, $dirAnt)
    {
        $motor = $this->pmu_uploads();
        wp_mkdir_p($dirAnt);
        $necesarios = [
            [$motor->ruta_analisis($nombre), 'analisis.json'],
            [$motor->ruta_config($nombre), 'config.json'],
        ];
        foreach ($necesarios as $par) {
            if (!is_file($par[0])) {
                throw new \RuntimeException('No se pudo respaldar la version anterior (falta '
                    . $par[1] . ').');
            }
        }
        $opcionales = [
            [$this->ruta_pdf($archivo), $archivo],
            [$motor->ruta_envolturas($nombre), 'envolturas.json'],
        ];
        foreach (array_merge($necesarios, $opcionales) as $par) {
            if (!is_file($par[0])) {
                continue;
            }
            if (!@copy($par[0], $dirAnt . DIRECTORY_SEPARATOR . $par[1])) {
                throw new \RuntimeException('No se pudo respaldar la version anterior.');
            }
        }
        return $dirAnt;
    }

    /** Restaura el respaldo `{ts}/anterior/` sobre el producto (C-10, byte a byte). */
    private function restaurar_producto($nombre, $archivo, $dirAnt)
    {
        if (!is_dir($dirAnt)) {
            throw new \RuntimeException('motor:reemplazo:respaldo:ausente');
        }
        $motor = $this->pmu_uploads();
        $destinos = [
            'analisis.json' => $motor->ruta_analisis($nombre),
            'config.json' => $motor->ruta_config($nombre),
            'envolturas.json' => $motor->ruta_envolturas($nombre),
        ];
        foreach ($destinos as $origen => $destino) {
            $ruta = $dirAnt . DIRECTORY_SEPARATOR . $origen;
            if (!is_file($ruta)) {
                // No existia antes del reemplazo: se quita lo que haya quedado.
                if (is_file($destino)) {
                    @unlink($destino);
                }
                continue;
            }
            if (!@copy($ruta, $destino)) {
                throw new \RuntimeException('No se pudo restaurar ' . $origen . '.');
            }
        }
        $pdf = $dirAnt . DIRECTORY_SEPARATOR . $archivo;
        if (is_file($pdf) && !@copy($pdf, $this->ruta_pdf($archivo))) {
            throw new \RuntimeException('No se pudo restaurar el PDF.');
        }
        return true;
    }

    /**
     * Reemplazo, paso 2 (spec 032, T012/T013): con el OK del admin **respalda**,
     * hace el swap **por archivo** (jamas borra la carpeta del producto) y
     * reescribe `config.json` remapeado con el mapa aceptado.
     * `migrar:false` = **cancelar**: descarta el staging y no toca nada (C-8).
     */
    public function handle_reemplazar_confirmar()
    {
        $this->seguridad('personalizador_pdf_reemplazar_confirmar');
        $archivo = isset($_POST['archivo']) ? sanitize_file_name($_POST['archivo']) : '';
        if (!$archivo || !is_file($this->ruta_pdf($archivo))) {
            $this->responder(false, [], 'pdf_inexistente');
        }
        $nombre = $this->nombre_de($archivo);
        $motor = $this->pmu_uploads();
        $ts = isset($_POST['ts']) ? (string)$_POST['ts'] : '';
        try {
            $dir = $motor->dir_reemplazo($nombre, $ts);
        } catch (\Throwable $e) {
            $this->responder(false, [], $e->getMessage());
        }
        $dirNuevo = $dir . DIRECTORY_SEPARATOR . 'nuevo';
        if (!is_dir($dirNuevo) || !is_file($dirNuevo . DIRECTORY_SEPARATOR . $archivo)) {
            $this->responder(false, [], 'motor:reemplazo:staging:ausente');
        }
        $migrar = true;
        if (isset($_POST['migrar'])) {
            $migrar = !in_array(strtolower((string)$_POST['migrar']), ['', '0', 'false', 'no'], true);
        }
        if (!$migrar) {
            $this->borrar_arbol($dirNuevo);
            $this->responder(true, ['cancelado' => true, 'archivo' => $archivo]);
        }
        $dirAnt = $dir . DIRECTORY_SEPARATOR . 'anterior';
        try {
            $pares = $this->pares_de_reemplazo($nombre, $dirNuevo);
            // 1) RESPALDO primero (C-5): sin respaldo no hay swap.
            $this->respaldar_producto($nombre, $archivo, $dirAnt);
            // 2) SWAP por archivo: el PDF nuevo entra a la carpeta del producto.
            if (!@rename($dirNuevo . DIRECTORY_SEPARATOR . $archivo, $this->ruta_pdf($archivo))) {
                throw new \RuntimeException('No se pudo mover el PDF nuevo.');
            }
            // 3) Dataset regenerado + config remapeado con el mapa ACEPTADO.
            $resumen = $this->analizar_y_guardar($archivo, $pares['mapa']);
        } catch (\Throwable $e) {
            // Un fallo a mitad de camino vuelve al estado previo: no se pierde nada.
            $restaurado = true;
            try {
                $this->restaurar_producto($nombre, $archivo, $dirAnt);
            } catch (\Throwable $e2) {
                $restaurado = false;
            }
            $this->responder(false, [], $e->getMessage() . ($restaurado
                ? ' (se restauro la version anterior)'
                : ' (ATENCION: no se pudo restaurar; usa Recuperar)'));
        }
        try {
            $motor->marcar_ultimo_reemplazo($nombre, $ts);
        } catch (\Throwable $e) {
            // sin puntero no hay recuperacion, pero el reemplazo ya quedo aplicado
        }
        // Retencion (INV-5/C-9): el `{ts}` conservado es el nuevo; los previos se van.
        $this->limpiar_staging_reemplazo($nombre, $ts);
        $avisos = array_merge($pares['avisos'], (array)($resumen['remapeo_avisos'] ?? []));
        $args = [
            'archivo' => $archivo,
            'grupos' => (int)($resumen['total_grupos'] ?? 0),
            'instancias' => (int)($resumen['total_instancias'] ?? 0),
            'respaldo' => $ts,
        ];
        if ($avisos) {
            $args['avisos'] = $avisos;
        }
        if (!empty($resumen['personalizacion_perdida'])) {
            $args['perdidos'] = $resumen['personalizacion_perdida'];
        }
        if (!empty($resumen['refs_sin_destino'])) {
            $args['refs_sin_destino'] = $resumen['refs_sin_destino'];
        }
        $this->responder(true, $args);
    }

    /** Recuperar la version anterior (spec 032, T016): restaura el ultimo respaldo. */
    public function handle_reemplazar_recuperar()
    {
        $this->seguridad('personalizador_pdf_reemplazar_recuperar');
        $archivo = isset($_POST['archivo']) ? sanitize_file_name($_POST['archivo']) : '';
        if (!$archivo || !is_file($this->ruta_pdf($archivo))) {
            $this->responder(false, [], 'pdf_inexistente');
        }
        $nombre = $this->nombre_de($archivo);
        $motor = $this->pmu_uploads();
        $ts = $motor->ultimo_reemplazo($nombre);
        if ($ts === null) {
            $this->responder(false, [], 'motor:reemplazo:respaldo:ausente');
        }
        try {
            $dirAnt = $motor->dir_reemplazo($nombre, $ts) . DIRECTORY_SEPARATOR . 'anterior';
            $this->restaurar_producto($nombre, $archivo, $dirAnt);
        } catch (\Throwable $e) {
            $this->responder(false, [], $e->getMessage());
        }
        // El respaldo SE CONSERVA: se puede volver a recuperar (C-11).
        $this->responder(true, ['archivo' => $archivo, 'respaldo' => $ts, 'restaurado' => true]);
    }

    /** Borra un PDF subido con todo su dataset, imagenes y salida. */
    public function handle_borrar()
    {
        $this->seguridad('personalizador_pdf_borrar');
        $archivo = isset($_POST['archivo']) ? sanitize_file_name($_POST['archivo']) : '';
        if (!$archivo || !is_file($this->ruta_pdf($archivo))) {
            $this->responder(false, [], 'pdf_inexistente');
        }
        $this->limpiar_datos_de($this->nombre_de($archivo));
        $this->responder(true);
    }

    /** Primer nombre libre: nombre.pdf, nombre-2.pdf, nombre-3.pdf... */
    private function nombre_disponible($archivo)
    {
        $base = substr($archivo, 0, -4); // sin .pdf
        for ($i = 2; ; $i++) {
            $candidato = $base . '-' . $i . '.pdf';
            if (!is_file($this->ruta_pdf($candidato))) {
                return $candidato;
            }
        }
    }

    /**
     * Borra el producto completo: pdfs/{nombre}/ (PDF + dataset) y
     * tmp/muestras/{nombre}/ (imagenes aplicadas, textos y salida de muestra).
     * Nunca toca orders/, ni lineas del carrito, ni otros productos (V-6).
     * Ademas limpia tmp/muestras/ huerfano (sin PDF correspondiente, D10/FR-014).
     */
    private function limpiar_datos_de($nombre)
    {
        $motor = $this->pmu_uploads();
        $dirs = [];
        try {
            $dirs[] = $motor->dir_pdf($nombre); // solo si existe (si no, lanza)
        } catch (\Throwable $e) {
            // Sin carpeta de producto: nada que borrar ahi.
        }
        $dirs[] = $motor->dir_tmp_muestras($nombre); // ruta sin crear ni validar
        foreach ($dirs as $dir) {
            $this->borrar_arbol($dir);
        }
        // spec 032 (INV-7): el staging y el respaldo del reemplazo tambien se van.
        try {
            $this->borrar_arbol($motor->dir_reemplazo($nombre, ''));
        } catch (\Throwable $e) {
            // sin carpeta de reemplazos: nada que borrar
        }
        $this->limpiar_muestras_huerfanas();
    }

    /** Borra carpetas de tmp/muestras/ sin PDF correspondiente (D10, FR-014). */
    private function limpiar_muestras_huerfanas()
    {
        try {
            $motor = $this->pmu_uploads();
            $raiz = $motor->dir_ambito('tmp') . DIRECTORY_SEPARATOR . 'muestras';
        } catch (\Throwable $e) {
            return;
        }
        if (!is_dir($raiz)) {
            return;
        }
        foreach ((array)glob($raiz . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) as $carpeta) {
            $pdf = basename($carpeta);
            try {
                $esperado = $motor->ruta_pdf($pdf);
            } catch (\Throwable $e) {
                continue; // Nombre no saneable: no es nuestro, no tocar.
            }
            if (!is_file($esperado)) {
                $this->borrar_arbol($carpeta);
            }
        }
    }

    /** Borrado recursivo de un directorio (archivos y subcarpetas). */
    private function borrar_arbol($dir)
    {
        if (!$dir || !is_dir($dir)) {
            return;
        }
        foreach ((array)glob($dir . DIRECTORY_SEPARATOR . '*') as $f) {
            if (is_dir($f)) {
                $this->borrar_arbol($f);
                continue;
            }
            @unlink($f);
        }
        @rmdir($dir);
    }
    /* ==================== Handlers: procesar y descargar ==================== */

    /** Ejecuta el motor: PDF + dataset + imagenes -> PDF editado. */
    public function handle_procesar()
    {
        $this->seguridad('personalizador_pdf_procesar');
        $archivo = isset($_POST['archivo']) ? sanitize_file_name($_POST['archivo']) : '';
        if (!$archivo || !is_file($this->ruta_pdf($archivo))) {
            $this->responder(false, [], 'pdf_inexistente');
        }
        $nombre = $this->nombre_de($archivo);
        $vista = $this->vista_grupos($nombre);
        if (!$vista || (!$vista['analisis'] && !$vista['config']['placeholders'])) {
            $this->responder(false, [], 'Este PDF no tiene datos analizados. Usa "Re-analizar".');
        }
        $datos = $vista['analisis'];

        /* === Puente TextMuy (v3.1): texto + estilo por grupo, 1 click === */

        $ids_dataset = [];
        foreach (($datos['grupos'] ?? []) as $g) {
            $ids_dataset[$g['id']] = true;
        }

        // 1) Persistir texto/estilo por grupo (mismo POST => estado coherente con lo procesado).
        // Plan 008: el puente manda texto_/estilo_ y el mapeo se guarda en
        // config.json placeholders[id] (nunca el analisis).
        foreach ($_POST as $campo => $valor) {
            if (!is_string($campo) || !preg_match('/^texto_([0-9A-Fa-f]{6})$/', $campo, $m)) {
                continue;
            }
            $gid = strtoupper($m[1]);
            if (!isset($ids_dataset[$gid])) {
                continue; // Grupo que ya no existe en el dataset actual.
            }
            $estilo = isset($_POST['estilo_' . $gid]) ? sanitize_key((string)wp_unslash($_POST['estilo_' . $gid])) : '';
            $texto = $this->limitar_texto(sanitize_text_field(wp_unslash($valor)));
            // Reflejo inmediato en config.json (el puente persiste por POST, no por AJAX suelto).
            try {
                $this->guardar_personalizacion($nombre, $gid, ($texto !== '' && $estilo !== '') ? 'texto' : 'limpiar', $texto, $estilo);
            } catch (\Throwable $e) {
                // El error del dataset se informa al final del procesado; el puente sigue.
            }
            $vista = $this->vista_grupos($nombre); // releer tras el reflejo (ids vigentes)
            $datos = $vista ? $vista['analisis'] : $datos;
            $ids_dataset = [];
            foreach (($datos['grupos'] ?? []) as $g) {
                $ids_dataset[$g['id']] = true;
            }
        }

        // Firma de imagen por bytes (PNG/WebP/JPG/GIF): el recorte del preview es WebP
        // (spec 026) y el render de texto es PNG. `PMU_Sesion` se carga perezoso.
        if (!class_exists('PMU_Sesion')) {
            require_once PERSONALIZADOR_PDF_PATH . 'inc' . DIRECTORY_SEPARATOR . 'class-pmu-sesion.php';
        }

        // 2) PNGs renderizados por el navegador (imagen_{id}) -> imagen del grupo.
        foreach ($_FILES as $campo => $file) {
            if (!is_string($campo) || !preg_match('/^imagen_([0-9A-Fa-f]{6})$/', $campo, $m)) {
                continue;
            }
            $gid = strtoupper($m[1]);
            if (!isset($ids_dataset[$gid])) {
                continue; // Nunca guardar archivos de ids inexistentes.
            }
            if (!is_array($file) || ($file['error'] ?? 1) !== UPLOAD_ERR_OK || empty($file['tmp_name'])) {
                $this->responder(false, [],
                    'No se pudo recibir el texto renderizado del grupo ' . strtoupper($gid)
                        . ' (revisa el tamano maximo de subida del servidor).');
            }
            // Firma de imagen real (PNG/WebP/JPG/GIF): el recorte del preview es WebP
            // (spec 026) y el render de texto es PNG. Se acepta cualquiera por su firma.
            $firma = PMU_Sesion::firma_imagen((string)@file_get_contents($file['tmp_name'], false, null, 0, 16));
            if ($firma === null) {
                $this->responder(false, [], 'El archivo del grupo ' . strtoupper($gid) . ' no es una imagen valida (PNG/WebP/JPG/GIF).');
            }
            try {
                $this->guardar_imagen($archivo, $gid, $file['tmp_name'], $firma['ext']);
            } catch (\Throwable $e) {
                $this->responder(false, [], $e->getMessage());
            }
        }

        // 2b) PNGs por instancia (imagen_{id}__{n}) -> variantes indexadas del grupo (spec 049).
        foreach ($_FILES as $campo => $file) {
            if (!is_string($campo) || !preg_match('/^imagen_([0-9A-Fa-f]{6})__(\d+)$/', $campo, $m)) {
                continue;
            }
            $gid = strtoupper($m[1]);
            $indice = (int)$m[2];
            if (!isset($ids_dataset[$gid]) || $indice < 1) {
                continue;
            }
            if (!is_array($file) || ($file['error'] ?? 1) !== UPLOAD_ERR_OK || empty($file['tmp_name'])) {
                $this->responder(false, [],
                    'No se pudo recibir la imagen por instancia del grupo ' . $gid
                        . ' (revisa el tamano maximo de subida del servidor).');
            }
            $firma = PMU_Sesion::firma_imagen((string)@file_get_contents($file['tmp_name'], false, null, 0, 16));
            if ($firma === null) {
                $this->responder(false, [], 'El archivo por instancia del grupo ' . $gid . ' no es una imagen valida (PNG/WebP/JPG/GIF).');
            }
            try {
                $this->guardar_imagen_indice($archivo, $gid, $indice, $file['tmp_name'], $firma['ext']);
            } catch (\Throwable $e) {
                $this->responder(false, [], $e->getMessage());
            }
        }

        /* === Fin puente: el motor recibe imagenes por id de grupo, sin cambios === */

        $rutas = $this->imagenes_de($nombre);
        try {
            $resultado = Motor::procesar($this->ruta_pdf($archivo), $datos, $rutas);
            $this->dir_muestras($nombre); // tmp/muestras/{pdf}/ (sobrescritura idempotente)
            $salida = $this->ruta_salida($nombre);
            file_put_contents($salida, $resultado['bytes']);
        } catch (\Throwable $e) {
            $this->responder(false, [], $e->getMessage());
        }
        set_transient(
            'personalizador_pdf_proceso',
            $resultado['resumen'] + ['archivo' => $archivo],
            HOUR_IN_SECONDS
        );
        $this->responder(true, [
            'ec_pdf' => $archivo,
            'grupos' => count($resultado['resumen']['grupos_aplicados'] ?? []),
            'instancias' => $resultado['resumen']['imagenes_insertadas'] ?? 0,
            'descarga' => $this->url_descarga_salida($nombre),
        ]);
    }

    /** URL firmada (nonce) para descargar la salida sin recargar (etapa 3). */
    private function url_descarga_salida($nombre)
    {
        return wp_nonce_url(
            admin_url('admin-post.php') . '?' . http_build_query([
                'action' => 'personalizador_pdf_descargar',
                'tipo' => 'salida',
                'archivo' => $nombre . '.pdf',
            ]),
            'personalizador_pdf_descargar'
        );
    }

    /** Descarga archivos: pdf | datos | placeholder | salida. */
    public function handle_descargar()
    {
        $this->seguridad('personalizador_pdf_descargar');
        $tipo = isset($_GET['tipo']) ? (string)$_GET['tipo'] : '';
        $archivo = isset($_GET['archivo']) ? sanitize_file_name($_GET['archivo']) : '';
        if ($tipo === 'placeholder') {
            // Generado al vuelo: no hay PNG de placeholder en disco (FR-009).
            $this->descargar_placeholder($archivo);
        }
        $nombre = $archivo ? $this->nombre_de($archivo) : '';
        $ruta = '';
        $descargar_como = '';
        switch ($tipo) {
            case 'pdf':
                $ruta = $this->ruta_pdf($archivo);
                $descargar_como = $archivo;
                break;
            case 'datos':
                $ruta = $this->pmu_uploads()->ruta_analisis($nombre);
                $descargar_como = $nombre . '-analisis.json';
                break;
            case 'salida':
                $ruta = $this->ruta_salida($nombre);
                $descargar_como = $nombre . '_procesado.pdf';
                break;
            default:
                wp_die('Tipo de descarga desconocido');
        }
        if (!$ruta || !is_file($ruta)) {
            wp_die('El archivo no esta disponible.');
        }
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . rawurlencode($descargar_como) . '"');
        header('Content-Length: ' . filesize($ruta));
        readfile($ruta);
        exit;
    }

    /**
     * Sirve el placeholder de un grupo como PNG generado al vuelo (T024).
     * Separable para tests: devuelve los bytes (o lanza) en vez de imprimirlos.
     */
    public function placeholder_bytes($archivo, $gid)
    {
        $nombre = $archivo ? $this->nombre_de($archivo) : '';
        $grupo = ($nombre !== '' && $gid !== '') ? $this->grupo_de($nombre, $gid) : null;
        if (!$grupo) {
            throw new \RuntimeException('Placeholder no disponible. Re-analiza el PDF.');
        }
        return PngWriter::bytes((int)$grupo['w'], (int)$grupo['h']);
    }

    /** Descarga HTTP del placeholder (wrapper fino sobre placeholder_bytes). */
    private function descargar_placeholder($archivo)
    {
        $gid = $this->id_recibido($_GET);
        try {
            $bytes = $this->placeholder_bytes($archivo, $gid);
        } catch (\Throwable $e) {
            wp_die($e->getMessage());
        }
        $grupo = $this->grupo_de($this->nombre_de($archivo), $gid);
        header('Content-Type: image/png');
        header('Content-Disposition: attachment; filename="' . $gid . '-' . (int)$grupo['w'] . 'x' . (int)$grupo['h'] . '.png"');
        header('Content-Length: ' . strlen($bytes));
        echo $bytes;
        exit;
    }

    /** Sirve en linea las imagenes aplicadas de un grupo (previews <img>). */
    public function handle_ver()
    {
        $this->seguridad('personalizador_pdf_ver');
        $tipo = isset($_GET['tipo']) ? (string)$_GET['tipo'] : '';
        $archivo = isset($_GET['archivo']) ? sanitize_file_name($_GET['archivo']) : '';
        $nombre = $archivo ? $this->nombre_de($archivo) : '';
        $ruta = '';
        if ($tipo === 'imagen') {
            $gid = $this->id_recibido($_GET);
            if ($gid === '') {
                wp_die('Id de grupo no valido');
            }
            $coincidencias = (array)glob($this->dir_imagenes($nombre) . DIRECTORY_SEPARATOR . $gid . '.*');
            $ruta = $coincidencias ? $coincidencias[0] : '';
        } elseif ($tipo === 'placeholder') {
            wp_die('El placeholder se genera al vuelo: usa la descarga con el id del grupo.');
        } else {
            wp_die('Tipo desconocido');
        }
        if (!$ruta || !is_file($ruta)) {
            wp_die('Archivo no disponible');
        }
        $mime = function_exists('mime_content_type') ? mime_content_type($ruta) : false;
        header('Content-Type: ' . ($mime ?: 'application/octet-stream'));
        header('Content-Length: ' . filesize($ruta));
        readfile($ruta);
        exit;
    }
}

Personalizador_PDF_Plugin::instance();

if (!class_exists('MuyUnicos_PDF_Generator')) {
    /**
     * Spec 017 (D6/FR-006): gancho que el tema Muy Únicos invoca desde el boton
     * "Generar PDF" de la pantalla del pedido (`inc/orders-files.php`, hoy
     * responde "Generador PDF no activo" porque esta clase no existia). Genera el
     * PDF del item desde su pool del manifest y publica la URL en `_urls_files`.
     * No depende del tema para existir: el tema solo la llama si esta definida.
     * Fail-safe: si el item no es de PMU o el plugin no esta, no hace nada.
     *
     * `$image_id` (biblioteca de medios del tema) no se usa: el PDF personalizado
     * se arma desde el pool del item (manifest.archivos[]), no desde una imagen
     * suelta.
     */
    class MuyUnicos_PDF_Generator
    {
        public static function generate($order, $item, $image_id = 0)
        {
            if (!is_object($item) || !method_exists($item, 'get_meta')
                || !is_object($order) || !method_exists($order, 'get_id')) {
                return false;
            }
            $itemKey = (string)$item->get_meta('_pmu_item_key', true);
            if ($itemKey === '') {
                return false;
            }
            $plugin = Personalizador_PDF_Plugin::instance();
            if (!$plugin || !method_exists($plugin, 'entregar_por_tema')) {
                return false;
            }
            $plugin->entregar_por_tema($order, $itemKey);
            return true;
        }
    }
}

/**
 * Activacion del plugin.
 *
 * Sin migracion aqui: los datos viven en uploads/pmu/ (Const. IV) y la
 * migracion unica de la raiz heredada uploads/personalizador-pdf se implementa
 * en la feature 007 (US6, T031/T032). El codigo vigente nunca lee esa raiz.
 */

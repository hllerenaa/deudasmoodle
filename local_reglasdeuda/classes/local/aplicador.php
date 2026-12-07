<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace local_reglasdeuda\local;

/**
 * Ejecuta las acciones de las reglas en cada require_login: bloquear plataforma,
 * bloqueo global de actividades y avisos en Area personal / cursos.
 *
 * Las reglas "bloquear recursos" cubren actividades concretas (por cmid) y/o todas las que
 * cumplan los filtros de tipo, categoria y curso.
 *
 * @package    local_reglasdeuda
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class aplicador {

    /**
     * Paginas que nunca se bloquean: las del plugin y los flujos forzados de Moodle (politicas, MFA,
     * cambio de contrasena, perfil obligatorio). Bloquearlas provoca bucles de redireccion.
     * Las que terminan en '/' son prefijos.
     */
    const SCRIPTS_LIBRES = [
        '/local/reglasdeuda/',
        '/admin/tool/policy/',
        '/admin/tool/mfa/',
        '/login/',
        '/user/policy.php',
        '/user/edit.php',
        '/user/editadvanced.php',
        '/course/switchrole.php', // "Volver a mi rol normal".
        '/pluginfile.php', // Imagen del mensaje en la pagina de bloqueo.
    ];

    /** Paginas donde se muestra el aviso de las reglas "solo mensaje". */
    const SCRIPTS_AVISO = ['/index.php', '/my/index.php', '/my/courses.php', '/course/view.php'];

    /** Servicios web (app movil) del libro de calificaciones. */
    const WS_CALIFICACIONES = [
        'gradereport_user_get_grade_items', 'gradereport_user_get_grades_table', 'gradereport_user_view_grade_report',
        'gradereport_overview_get_course_grades', 'gradereport_overview_view_grade_report', 'core_grades_get_grades',
    ];

    /** Servicios web (app movil) con la nota o la retroalimentacion de una actividad. */
    const WS_RETRO = [
        'mod_assign_get_grades', 'mod_quiz_get_attempt_review', 'mod_quiz_get_user_best_grade',
        'mod_quiz_get_quiz_feedback_for_grade',
    ];

    /** CSS que oculta la nota y la retroalimentacion en la pagina de la actividad. */
    const OCULTAR_RETRO = [
        // Tarea: seccion "Comentarios de retroalimentacion" (nota, calificado por, comentarios, archivos).
        'assign' => '.path-mod-assign .feedback{display:none!important}',
        // Cuestionario: tabla de intentos (calificacion, revision) y "Su calificacion final..." con la retroalimentacion.
        'quiz' => '.path-mod-quiz .quizattemptsummary,.path-mod-quiz #feedback{display:none!important}',
        // Libro de calificaciones (si no esta bloqueado entero): informe del usuario sin nota, porcentaje, letra,
        // posicion, retroalimentacion ni aporte al total; informe general solo con el nombre del curso.
        'libro' => '.user-grade .column-grade,.user-grade .column-percentage,.user-grade .column-lettergrade,' .
            '.user-grade .column-rank,.user-grade .column-feedback,.user-grade .column-contributiontocoursetotal,' .
            '#overview-grade th:not(.c0),#overview-grade td:not(.c0){display:none!important}',
    ];

    /** @var string[] CSS de esta pagina (ocultar notas y retroalimentacion). */
    private static $estilos = [];

    /** @var array claves ya procesadas en esta peticion (require_login puede llamarse varias veces). */
    private static $hecho = [];

    /** @var bool mostrar los avisos en cualquier pagina (pagina de Diagnostico) */
    public static $forzar = false;

    /**
     * Al iniciar sesion, con cualquier tipo de autenticacion (manual, correo, Google/Microsoft, LDAP,
     * CAS, SAML...): si una regla "Bloquear plataforma" aplica, la primera pagina sera la de bloqueo.
     * Administradores y docentes quedan exentos (evaluador::esta_exento). Nunca rompe el ingreso.
     */
    public static function al_ingresar(): void {
        global $SESSION, $CFG, $USER;
        try {
            if (CLI_SCRIPT || !empty($CFG->upgraderunning) || !get_config('local_reglasdeuda', 'habilitado')) {
                return;
            }
            if (!isloggedin() || isguestuser() || \core\session\manager::is_loggedinas()) {
                return;
            }
            // Al ingresar siempre se consulta la API de nuevo: una respuesta guardada podia venir de antes
            // de cargar la cedula (p. ej. cuentas de Microsoft con el Numero de ID vacio) o de antes de la deuda.
            evaluador::olvidar_usuario((int)$USER->id);
            foreach (reglas::activas_por_accion(reglas::ACCION_BLOQUEAR) as $regla) {
                if (self::aplica($regla, ['curso' => null, 'cmid' => null])) {
                    $SESSION->wantsurl = (new \moodle_url('/local/reglasdeuda/bloqueado.php',
                        ['regla' => $regla->id]))->out(false);
                    return;
                }
            }
        } catch (\Throwable $e) {
            debugging('local_reglasdeuda: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }

    /**
     * Olvida lo ya procesado en esta peticion (Diagnostico genera el aviso dos veces).
     */
    public static function reiniciar(): void {
        self::$hecho = [];
    }

    /** @var string[] avisos pendientes de mostrar en esta pagina (p.ej. el de una actividad bloqueada). */
    private static $pendientes = [];

    /**
     * Punto de entrada desde local_reglasdeuda_after_require_login().
     *
     * @param mixed $courseorid curso, id o null
     * @param \cm_info|\stdClass|null $cm
     * @param bool $preventredirect true en AJAX/WS/app: no se puede redirigir, se lanza excepcion
     * @throws \moodle_exception componente local_reglasdeuda cuando no se puede redirigir
     */
    public static function despues_de_login($courseorid, $cm, bool $preventredirect): void {
        global $USER, $SCRIPT, $CFG;

        if (CLI_SCRIPT || during_initial_install() || !empty($CFG->upgraderunning)) {
            return;
        }
        if (!isloggedin() || isguestuser()) {
            return;
        }
        if (self::primera_vez('huella')) {
            archivos::purgar_si_cambiaron();
        }
        if ((defined('NO_SITEPOLICY_CHECK') && NO_SITEPOLICY_CHECK) || self::script_libre((string)$SCRIPT)) {
            return;
        }
        self::ir_a_configuracion_tras_instalar($preventredirect);
        if (!get_config('local_reglasdeuda', 'habilitado')) {
            return;
        }
        $reglas = reglas::activas();
        if (!$reglas) {
            return;
        }

        // App movil, servicios web y AJAX: no hay redireccion posible; se corta con una excepcion.
        $sinredireccion = $preventredirect || AJAX_SCRIPT || (defined('WS_SERVER') && WS_SERVER);
        $curso = self::curso($courseorid);
        $contexto = ['curso' => $curso, 'cmid' => $cm ? (int)$cm->id : null];

        if (self::primera_vez('bloquear')) {
            foreach (reglas::activas_por_accion(reglas::ACCION_BLOQUEAR) as $regla) {
                if (self::aplica($regla, $contexto)) {
                    self::cortar($sinredireccion, new \moodle_url('/local/reglasdeuda/bloqueado.php', ['regla' => $regla->id]));
                }
            }
        }

        if ($cm && $curso && self::primera_vez('cm' . $cm->id)) {
            self::bloquear_actividad($cm, $curso, $contexto, $sinredireccion);
        }

        if (self::primera_vez('calificaciones' . ($cm ? $cm->id : ''))) {
            self::bloquear_calificaciones($cm, $curso, $contexto, $sinredireccion);
        }
    }

    /**
     * Opciones "Bloquear libro de calificaciones" y "Bloquear notas y retroalimentacion en las actividades".
     *
     * - Libro de calificaciones: todos los informes de notas (/grade/report/..., notas del perfil del curso)
     *   y sus servicios web (app movil) llevan a la pagina de bloqueo.
     * - Actividades calificadas: la revision del cuestionario lleva a la pagina de bloqueo; en la tarea y
     *   el cuestionario se ocultan la nota y la retroalimentacion (se ve el mensaje de la regla). En el libro
     *   de calificaciones (si no esta bloqueado entero) se ocultan las columnas de notas y retroalimentacion.
     *
     * No se aplica a quien puede ver todas las notas del curso (docentes) ni a quien esta exento del bloqueo
     * de plataforma (administradores, gestores, docentes).
     *
     * @param \cm_info|\stdClass|null $cm
     * @param \stdClass|null $curso
     * @param array $contexto
     * @param bool $sinredireccion
     */
    private static function bloquear_calificaciones($cm, ?\stdClass $curso, array $contexto, bool $sinredireccion): void {
        global $SCRIPT, $USER;
        $script = (string)$SCRIPT;
        $wsfuncion = (defined('WS_SERVER') && WS_SERVER) ? optional_param('wsfunction', '', PARAM_ALPHANUMEXT) : '';
        $modname = $cm ? ($cm->modname ?? '') : '';

        $libro = self::es_libro_calificaciones($script) || in_array($wsfuncion, self::WS_CALIFICACIONES, true);
        $retroweb = $cm && in_array($modname, recursos::MODULOS_ENTREGA, true);
        $retrows = in_array($wsfuncion, self::WS_RETRO, true);
        if (!$libro && !$retroweb && !$retrows) {
            return;
        }
        $reglas = array_filter(reglas::activas(), function($r) {
            return !empty($r->bloqcalificaciones) || !empty($r->bloqretro);
        });
        if (!$reglas || self::ve_todas_las_notas($curso)) {
            return;
        }
        if ($libro) {
            // Primero el bloqueo completo del libro: tiene prioridad sobre ocultar solo las notas.
            foreach ($reglas as $regla) {
                if (!empty($regla->bloqcalificaciones) && self::aplica($regla, $contexto)) {
                    self::cortar($sinredireccion, new \moodle_url('/local/reglasdeuda/bloqueado.php',
                        ['regla' => $regla->id, 'curso' => $curso ? $curso->id : 0, 'motivo' => 'calificaciones']));
                }
            }
        }
        foreach ($reglas as $regla) {
            if (empty($regla->bloqretro) || !self::aplica($regla, $contexto, $evaluacion)) {
                continue;
            }
            if ($libro) {
                // "Notas y retroalimentacion" sin bloquear el libro: se ve la lista de items, sin notas ni
                // retroalimentacion. En la app/servicios web no se puede ocultar una columna: se corta.
                if ($sinredireccion || $wsfuncion !== '') {
                    throw new \moodle_exception('accesorestringido', 'local_reglasdeuda');
                }
                self::$estilos['libro'] = self::OCULTAR_RETRO['libro'];
                if (self::primera_vez('avisolibro')) {
                    self::$pendientes[] = mensaje::contexto($regla, $evaluacion, $USER, $contexto);
                }
                return;
            }
            if ($retrows) {
                throw new \moodle_exception('accesorestringido', 'local_reglasdeuda');
            }
            if ($modname === 'quiz' && $script === '/mod/quiz/review.php') {
                self::cortar($sinredireccion, new \moodle_url('/local/reglasdeuda/bloqueado.php',
                    ['regla' => $regla->id, 'cmid' => $cm->id, 'motivo' => 'retro']));
            }
            if (!$sinredireccion && $script === '/mod/' . $modname . '/view.php') {
                // Se ve la actividad, sin nota ni retroalimentacion, con el mensaje de la regla.
                self::$estilos[$modname] = self::OCULTAR_RETRO[$modname];
                if (self::primera_vez('avisocm' . $cm->id)) {
                    self::$pendientes[] = mensaje::contexto($regla, $evaluacion, $USER, $contexto);
                }
            }
            return;
        }
    }

    /**
     * La pagina es parte del libro de calificaciones (cualquier informe de notas).
     *
     * @param string $script
     * @return bool
     */
    private static function es_libro_calificaciones(string $script): bool {
        if (strpos($script, '/grade/report/') === 0) {
            return true;
        }
        // Perfil del usuario en el curso: pestanas "Calificaciones" / "Informe de calificaciones".
        return $script === '/course/user.php' && in_array(optional_param('mode', '', PARAM_ALPHA), ['grade', 'grades'], true);
    }

    /**
     * Docentes y exentos: pueden ver las notas aunque tengan deuda (necesitan calificar).
     *
     * @param \stdClass|null $curso
     * @return bool
     */
    private static function ve_todas_las_notas(?\stdClass $curso): bool {
        global $USER;
        if ($curso && has_capability('moodle/grade:viewall', \context_course::instance($curso->id))) {
            return true;
        }
        return evaluador::motivo_exencion((int)$USER->id) !== '';
    }

    /**
     * Bloqueo de recursos: la actividad la eligio el docente (en su configuracion) o el admin (IDs o filtros).
     * En modo "entregar" (tarea/cuestionario) se puede ver la actividad, con el aviso; se bloquea solo
     * iniciar el intento o agregar/enviar la entrega.
     *
     * @param \cm_info|\stdClass $cm
     * @param \stdClass $curso
     * @param array $contexto
     * @param bool $sinredireccion
     */
    private static function bloquear_actividad($cm, \stdClass $curso, array $contexto, bool $sinredireccion): void {
        global $SCRIPT, $USER;
        $config = recursos::de_actividad((int)$cm->id);
        foreach (recursos::reglas() as $regla) {
            $modo = null;
            if ($config && (int)$config->reglaid === (int)$regla->id) {
                $modo = $config->modo;
            } else if (self::cubre_actividad($regla, $cm, $curso)) {
                $modo = recursos::MODO_ENTRAR;
            }
            if ($modo === null || !self::aplica($regla, $contexto, $evaluacion)) {
                continue;
            }
            $modname = $cm->modname ?? '';
            // Excepciones del docente: ven el mensaje, pero pueden realizar la actividad.
            $exceptuado = $config && (int)$config->reglaid === (int)$regla->id
                && in_array((int)$USER->id, array_map('intval', reglas::csv($config->excepciones ?? '')), true);
            $soloentrega = $modo === recursos::MODO_ENTREGAR && in_array($modname, recursos::MODULOS_ENTREGA, true);
            if (!$exceptuado && !$soloentrega) {
                // Toda la actividad: pagina de bloqueo con el mensaje.
                self::cortar($sinredireccion, new \moodle_url('/local/reglasdeuda/bloqueado.php',
                    ['regla' => $regla->id, 'cmid' => $cm->id]));
            }
            if (!$exceptuado && recursos::es_accion_de_entrega($modname, (string)$SCRIPT)) {
                // Entrar directo a entregar/iniciar: vuelve a la actividad (alli ve el mensaje y los botones desactivados).
                self::cortar($sinredireccion, new \moodle_url('/mod/' . $modname . '/view.php', ['id' => $cm->id]));
            }
            if (!$sinredireccion && self::primera_vez('avisocm' . $cm->id)) {
                // Ve la actividad con el mensaje; si no esta exceptuado, los botones de entregar/iniciar se desactivan.
                $c = mensaje::contexto($regla, $evaluacion, $USER, $contexto);
                $c['desactivar'] = !$exceptuado;
                self::$pendientes[] = $c;
            }
        }
    }

    /**
     * HTML de los avisos de esta pagina: reglas "solo mensaje" (Pagina principal, Area personal,
     * Mis cursos, cursos) y avisos pendientes (actividad bloqueada que se puede ver).
     *
     * Se inserta al inicio del <body> (gancho que todos los temas llaman) y un script lo mueve al inicio
     * del contenido principal. Asi no depende de que el tema muestre las notificaciones de Moodle.
     *
     * @return string
     */
    public static function html_avisos(): string {
        global $USER, $SCRIPT, $CFG, $PAGE;
        if (CLI_SCRIPT || AJAX_SCRIPT || during_initial_install() || !empty($CFG->upgraderunning)) {
            return '';
        }
        if (!isloggedin() || isguestuser() || !get_config('local_reglasdeuda', 'habilitado')) {
            return '';
        }
        // Respaldo del bloqueo de plataforma para paginas que no llaman a require_login (p. ej. la portada
        // tras un ingreso con Google/Microsoft/SAML/CAS): se lleva al usuario a la pagina de bloqueo.
        if (!self::$forzar && !self::script_libre((string)$SCRIPT) && self::primera_vez('bloquear')) {
            foreach (reglas::activas_por_accion(reglas::ACCION_BLOQUEAR) as $regla) {
                if (self::aplica($regla, ['curso' => null, 'cmid' => null])) {
                    $url = new \moodle_url('/local/reglasdeuda/bloqueado.php', ['regla' => $regla->id]);
                    return \html_writer::tag('style', 'body>*{visibility:hidden}') .
                        \html_writer::script('window.location.replace(' . json_encode($url->out(false)) . ');');
                }
            }
        }
        $avisos = self::$pendientes;
        self::$pendientes = [];
        if ((self::$forzar || in_array($SCRIPT, self::SCRIPTS_AVISO, true)) && self::primera_vez('avisar')) {
            $curso = ($PAGE->course && $PAGE->course->id != SITEID) ? $PAGE->course : null;
            $contexto = ['curso' => $curso, 'cmid' => null];
            foreach (reglas::activas_por_accion(reglas::ACCION_AVISAR) as $regla) {
                if (self::aplica($regla, $contexto, $evaluacion)) {
                    $avisos[] = mensaje::contexto($regla, $evaluacion, $USER, $contexto);
                }
            }
        }
        $estilos = self::$estilos ? \html_writer::tag('style', implode('', self::$estilos)) : '';
        self::$estilos = [];
        return $estilos . ($avisos ? mensaje::envolver_avisos($avisos) : '');
    }

    /**
     * Tras instalar o actualizar, lleva al administrador a la pantalla del plugin una sola vez,
     * cuando Moodle ya no tiene actualizaciones pendientes.
     *
     * @param bool $preventredirect
     */
    private static function ir_a_configuracion_tras_instalar(bool $preventredirect): void {
        if ($preventredirect || AJAX_SCRIPT || (defined('WS_SERVER') && WS_SERVER) || !is_siteadmin()) {
            return;
        }
        if (!get_config('local_reglasdeuda', 'irconfiguracion') || (function_exists('moodle_needs_upgrading') && moodle_needs_upgrading())) {
            return;
        }
        unset_config('irconfiguracion', 'local_reglasdeuda');
        redirect(new \moodle_url('/local/reglasdeuda/index.php'));
    }

    /**
     * La regla de restriccion cubre esta actividad: esta en la lista concreta o cumple los filtros.
     *
     * @param \stdClass $regla
     * @param \cm_info|\stdClass $cm
     * @param \stdClass $curso
     * @return bool
     */
    public static function cubre_actividad(\stdClass $regla, $cm, \stdClass $curso): bool {
        if (in_array((int)$cm->id, array_map('intval', reglas::csv($regla->actividades)), true)) {
            return true;
        }
        if (empty($regla->globalactivo)) {
            return false;
        }
        $cursos = array_map('intval', reglas::csv($regla->globalcursos));
        if ($cursos && !in_array((int)$curso->id, $cursos, true)) {
            return false;
        }
        $modulos = reglas::csv($regla->globalmodulos);
        $modname = $cm->modname ?? '';
        if ($modulos && !in_array($modname, $modulos, true)) {
            return false;
        }
        $categorias = array_map('intval', reglas::csv($regla->globalcategorias));
        if ($categorias && !self::en_categorias((int)$curso->category, $categorias)) {
            return false;
        }
        return true;
    }

    /**
     * @param string $script
     * @return bool
     */
    private static function script_libre(string $script): bool {
        foreach (self::SCRIPTS_LIBRES as $libre) {
            if (substr($libre, -1) === '/' ? strpos($script, $libre) === 0 : $script === $libre) {
                return true;
            }
        }
        return false;
    }

    /**
     * Redirige a la pagina de bloqueo o, si no se puede (AJAX/WS/app), lanza la excepcion.
     *
     * @param bool $sinredireccion
     * @param \moodle_url $url
     */
    private static function cortar(bool $sinredireccion, \moodle_url $url): void {
        if ($sinredireccion) {
            throw new \moodle_exception('accesorestringido', 'local_reglasdeuda');
        }
        redirect($url);
    }

    /**
     * La categoria o alguna de sus categorias padre esta en la lista.
     *
     * @param int $categoriaid
     * @param int[] $categorias
     * @return bool
     */
    private static function en_categorias(int $categoriaid, array $categorias): bool {
        $categoria = \core_course_category::get($categoriaid, IGNORE_MISSING, true);
        if (!$categoria) {
            return false;
        }
        $ruta = array_map('intval', array_filter(explode('/', $categoria->path)));
        return (bool)array_intersect($ruta, $categorias);
    }

    /**
     * @param \stdClass $regla
     * @param array $contexto
     * @param array|null $evaluacion salida: resultado de la evaluacion
     * @return bool
     */
    private static function aplica(\stdClass $regla, array $contexto, ?array &$evaluacion = null): bool {
        global $USER;
        if (evaluador::esta_exento($regla, (int)$USER->id)) {
            return false;
        }
        $evaluacion = evaluador::evaluar($regla, $USER, $contexto);
        return $evaluacion['aplica'];
    }

    /**
     * @param string $clave
     * @return bool
     */
    private static function primera_vez(string $clave): bool {
        if (isset(self::$hecho[$clave])) {
            return false;
        }
        self::$hecho[$clave] = true;
        return true;
    }

    /**
     * @param mixed $courseorid
     * @return \stdClass|null curso (null para la portada o sin curso)
     */
    private static function curso($courseorid): ?\stdClass {
        if (is_object($courseorid)) {
            return $courseorid->id == SITEID ? null : $courseorid;
        }
        if ($courseorid && $courseorid != SITEID) {
            return get_course((int)$courseorid);
        }
        return null;
    }
}

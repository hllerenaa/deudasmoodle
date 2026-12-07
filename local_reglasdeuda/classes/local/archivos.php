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
 * Verificacion de los archivos instalados contra archivos.json (lo genera build.py con el sha1 de cada
 * archivo del ZIP). Sirve para detectar archivos que el antivirus del hosting borro o modifico.
 *
 * @package    local_reglasdeuda
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class archivos {

    /**
     * Compara los archivos del plugin con el manifiesto.
     *
     * @return array ['faltan' => string[], 'cambiados' => string[], 'sinmanifiesto' => bool]
     */
    public static function verificar(): array {
        $raiz = dirname(__DIR__, 2);
        $manifiesto = json_decode((string)@file_get_contents($raiz . '/archivos.json'), true);
        if (!is_array($manifiesto)) {
            return ['faltan' => [], 'cambiados' => [], 'sinmanifiesto' => true];
        }
        $faltan = [];
        $cambiados = [];
        foreach ($manifiesto as $ruta => $sha1) {
            $archivo = $raiz . '/' . $ruta;
            if (!is_file($archivo)) {
                $faltan[] = $ruta;
            } else if (sha1_file($archivo) !== $sha1) {
                $cambiados[] = $ruta;
            }
        }
        return ['faltan' => $faltan, 'cambiados' => $cambiados, 'sinmanifiesto' => false];
    }

    /**
     * require_once de un archivo del plugin; si falta, un error claro en lugar de "Failed opening required".
     *
     * @param string $ruta relativa a la carpeta del plugin
     * @throws \moodle_exception
     */
    public static function requerir(string $ruta): void {
        $archivo = dirname(__DIR__, 2) . '/' . $ruta;
        if (!is_file($archivo)) {
            throw new \moodle_exception('archivofaltante', 'local_reglasdeuda', '', $ruta);
        }
        require_once($archivo);
    }

    /**
     * Aviso HTML si faltan o cambiaron archivos ('' si todo esta bien).
     *
     * @param bool $detalle incluir la lista de archivos
     * @return string
     */
    public static function aviso(bool $detalle = false): string {
        global $OUTPUT;
        $r = self::verificar();
        if (!$r['faltan'] && !$r['cambiados']) {
            return '';
        }
        $texto = get_string('verificacion_problema', 'local_reglasdeuda',
            ['faltan' => count($r['faltan']), 'cambiados' => count($r['cambiados'])]);
        if ($detalle) {
            $lista = array_merge(
                array_map(function($f) {
                    return get_string('verificacion_falta', 'local_reglasdeuda', s($f));
                }, $r['faltan']),
                array_map(function($f) {
                    return get_string('verificacion_cambiado', 'local_reglasdeuda', s($f));
                }, $r['cambiados'])
            );
            $texto .= \html_writer::alist($lista);
        }
        return $OUTPUT->notification($texto, 'error');
    }

    /**
     * Huella de los archivos del plugin (ruta, fecha de modificacion y tamano). Cambia cuando se copian
     * o editan archivos en el servidor, aunque no se haya subido $plugin->version.
     *
     * @return string
     */
    public static function huella(): string {
        $raiz = dirname(__DIR__, 2);
        $lineas = [];
        $iterador = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($raiz, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterador as $archivo) {
            if ($archivo->isFile()) {
                $lineas[] = substr($archivo->getPathname(), strlen($raiz)) . ':' . $archivo->getMTime() . ':' .
                    $archivo->getSize();
            }
        }
        sort($lineas);
        return sha1(implode("\n", $lineas));
    }

    /**
     * Purga las caches de Moodle si los archivos del plugin cambiaron desde la ultima vez (textos del idioma,
     * JavaScript, clases nuevas). Moodle solo purga al subir $plugin->version; esto cubre copiar o editar
     * archivos sin cambiar la version. Solo para administradores (la revision recorre la carpeta del plugin).
     */
    public static function purgar_si_cambiaron(): void {
        if (AJAX_SCRIPT || (defined('WS_SERVER') && WS_SERVER) || !is_siteadmin()) {
            return;
        }
        $huella = self::huella();
        if (get_config('local_reglasdeuda', 'huellaarchivos') === $huella) {
            return;
        }
        set_config('huellaarchivos', $huella, 'local_reglasdeuda');
        purge_all_caches();
    }
}

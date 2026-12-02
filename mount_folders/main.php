<?php
/*
 * mount_folders — плагин Dune HD.
 *
 * Монтирует внутренние папки плеера (flashdata, config, tmp, firmware,
 * firmware_ext) в папку "dune" на внешнем накопителе:
 *
 *     $FS_PREFIX/flashdata   -> /storage/XXXX-XXXX/dune/flashdata
 *     $FS_PREFIX/config      -> /storage/XXXX-XXXX/dune/config
 *     ...
 *
 * и умеет эти монтирования снимать.
 *
 * Экраны:
 *   - "Монтировать папки"   — выполнить bind-mount всех папок;
 *   - "Демонтировать папки" — снять монтирования;
 *   - "Обновить состояние"  — перечитать /proc/mounts.
 *
 * Команды выполняются от root через /system/dunehd/dunehd_service.
 * Работает на Android-прошивках Dune HD (r24/r25).
 */

define('MF_PLUGIN_NAME', 'mount_folders');
define('MF_FOLDERS', 'flashdata config tmp firmware firmware_ext');

/* ------------------------------------------------------------------ */
/* Служебные функции                                                   */
/* ------------------------------------------------------------------ */

function mf_log($message)
{
    if (function_exists('hd_print'))
        hd_print('[mount_folders] ' . $message);
}

function mf_install_dir()
{
    if (class_exists('DuneSystem')
        && isset(DuneSystem::$properties['install_dir_path'])
        && DuneSystem::$properties['install_dir_path'] != '')
    {
        return rtrim(DuneSystem::$properties['install_dir_path'], '/');
    }
    return rtrim(dirname(__FILE__), '/');
}

function mf_fs_prefix()
{
    $prefix = getenv('FS_PREFIX');
    if ($prefix !== false && $prefix != '')
        return rtrim($prefix, '/');

    $install = mf_install_dir();
    if (preg_match('~^(.*)/flashdata/plugins/[^/]+$~', $install, $m))
        return $m[1];

    return '/data/data/com.dunehd.app';
}

function mf_data_dir()
{
    $dir = '';
    if (class_exists('DuneSystem') && isset(DuneSystem::$properties['data_dir_path']))
        $dir = DuneSystem::$properties['data_dir_path'];

    if ($dir == '')
        $dir = mf_fs_prefix() . '/flashdata/plugins_data/' . MF_PLUGIN_NAME;

    $dir = rtrim($dir, '/');
    if (!is_dir($dir))
        @mkdir($dir, 0777, true);

    return $dir;
}

function mf_saved_base()
{
    $file = mf_data_dir() . '/base.txt';
    if (!is_file($file))
        return '';

    $value = @file_get_contents($file);
    if (!is_string($value))
        return '';

    $value = trim($value);
    if ($value == '' || strpos($value, "\n") !== false)
        return '';

    return rtrim($value, '/');
}

function mf_save_base($base)
{
    @file_put_contents(mf_data_dir() . '/base.txt', rtrim($base, '/') . "\n");
}

function mf_add_unique(&$list, $path)
{
    $path = rtrim($path, '/');
    if ($path == '' || in_array($path, $list))
        return;
    $list[] = $path;
}

function mf_add_root(&$roots, $path)
{
    $path = rtrim($path, '/');
    if ($path == '' || !is_dir($path))
        return;
    mf_add_unique($roots, $path);
}

function mf_add_candidate(&$list, $path)
{
    $path = rtrim($path, '/');
    if ($path == '' || !is_dir($path))
        return;
    mf_add_unique($list, $path);
}

/*
 * Разбор /tmp/run/storage_list.xml: берём mount_path всех накопителей,
 * кроме persistfs.
 */
function mf_parse_storage_list($xml)
{
    $result = array();

    if (!function_exists('simplexml_load_string'))
        return $result;

    $prev = libxml_use_internal_errors(true);
    $doc = simplexml_load_string($xml);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);

    if ($doc === false)
        return $result;

    $nodes = $doc->xpath('//*');
    if (!is_array($nodes))
        return $result;

    foreach ($nodes as $node)
    {
        $mount = '';
        $persist = '';

        $attrs = $node->attributes();
        if (is_object($attrs))
        {
            if (isset($attrs['mount_path']))
                $mount = (string)$attrs['mount_path'];
            if (isset($attrs['is_persistfs_capable']))
                $persist = (string)$attrs['is_persistfs_capable'];
        }

        if ($mount == '' && isset($node->mount_path))
            $mount = (string)$node->mount_path;
        if ($persist == '' && isset($node->is_persistfs_capable))
            $persist = (string)$node->is_persistfs_capable;

        if ($mount == '' || $persist == '1'
            || strtolower($persist) == 'true' || strtolower($persist) == 'yes')
            continue;

        mf_add_unique($result, $mount);
    }

    return $result;
}

/*
 * Корни накопителей (пути без /dune).
 * Сначала mount_path из storage_list.xml (основной накопитель Dune),
 * затем /storage/*, /mnt/media_rw/* и т.п.
 */
function mf_storage_roots()
{
    $roots = array();

    $xml = @file_get_contents('/tmp/run/storage_list.xml');
    if (is_string($xml) && $xml != '')
    {
        $from_list = mf_parse_storage_list($xml);
        foreach ($from_list as $root)
            mf_add_root($roots, $root);

        if (count($from_list) == 0)
        {
            /* Запасной разбор, если SimpleXML не справился. */
            $paths = array();
            if (preg_match_all('~<[^>]*\bmount_path\s*=\s*"([^"]+)"[^>]*>~i', $xml, $m))
            {
                foreach ($m[0] as $i => $tag)
                {
                    if (preg_match('~is_persistfs_capable\s*=\s*"1"~i', $tag))
                        continue;
                    $paths[] = $m[1][$i];
                }
            }
            if (preg_match_all('~<mount_path>\s*([^<]+?)\s*</mount_path>~i', $xml, $m))
                $paths = array_merge($paths, $m[1]);

            foreach ($paths as $p)
                mf_add_root($roots, $p);
        }
    }

    $bases = array('/storage', '/mnt/media_rw', '/mnt/usb', '/mnt/usbhost');
    foreach ($bases as $base)
    {
        $dirs = @glob($base . '/*', GLOB_ONLYDIR);
        if (!is_array($dirs))
            continue;

        foreach ($dirs as $dir)
        {
            $name = basename($dir);
            if ($name == 'self' || $name == '0')
                continue;

            if ($name == 'emulated')
            {
                mf_add_root($roots, $dir . '/0');
                continue;
            }

            mf_add_root($roots, $dir);
        }
    }

    mf_add_root($roots, '/storage/emulated/0');

    return $roots;
}

/*
 * Возвращает array(существующие папки dune, лучшая из них, корни накопителей).
 */
function mf_storage_candidates()
{
    $roots = mf_storage_roots();
    $list = array();

    foreach ($roots as $root)
        mf_add_candidate($list, $root . '/dune');

    $best = '';
    $best_score = -1;
    foreach ($list as $cand)
    {
        $score = 0;
        if (strpos($cand, '/emulated/') === false)
            $score += 4;
        if (is_dir($cand . '/flashdata'))
            $score += 2;
        if (is_dir($cand . '/config'))
            $score += 1;

        if ($score > $best_score)
        {
            $best_score = $score;
            $best = $cand;
        }
    }

    return array($list, $best, $roots);
}

function mf_resolve_base()
{
    $saved = mf_saved_base();

    if ($saved != '' && is_dir($saved))
        return $saved;

    $result = mf_storage_candidates();

    /*
     * Сохранённая папка dune отсутствует, но её накопитель подключён —
     * вернём сохранённый путь, сценарий создаст папку при монтировании.
     */
    if ($saved != '' && in_array(dirname($saved), $result[2]))
        return $saved;

    if ($result[1] != '')
        return $result[1];

    if (count($result[2]) > 0)
    {
        /*
         * Папки dune нигде нет — создадим её на основном накопителе Dune
         * (/tmp/mnt/D), иначе на первом внешнем, иначе на первом доступном.
         */
        foreach ($result[2] as $root)
        {
            if (rtrim($root, '/') == '/tmp/mnt/D')
                return rtrim($root, '/') . '/dune';
        }

        foreach ($result[2] as $root)
        {
            if (strpos($root, '/emulated') === false)
                return rtrim($root, '/') . '/dune';
        }

        return rtrim($result[2][0], '/') . '/dune';
    }

    return '';
}

/*
 * Точки монтирования из /proc/mounts: путь => устройство.
 */
function mf_mount_points()
{
    $points = array();
    $data = @file_get_contents('/proc/mounts');
    if (!is_string($data))
        return $points;

    foreach (explode("\n", $data) as $line)
    {
        $line = trim($line);
        if ($line == '')
            continue;

        $parts = preg_split('~\s+~', $line);
        if (count($parts) >= 2)
            $points[$parts[1]] = $parts[0];
    }

    return $points;
}

function mf_short_text($text, $limit)
{
    $text = str_replace(array("\r", "\n"), ' ', $text);
    if (function_exists('mb_strlen') && function_exists('mb_substr'))
    {
        if (mb_strlen($text, 'UTF-8') > $limit)
            return mb_substr($text, 0, $limit - 3, 'UTF-8') . '...';
        return $text;
    }

    if (strlen($text) > $limit)
        return substr($text, 0, $limit - 3) . '...';
    return $text;
}

function mf_is_mounted_path($path, $points)
{
    if (isset($points[$path]))
        return true;

    /* /storage/XXXX может быть ссылкой на /mnt/media_rw/XXXX */
    $real = @realpath($path);
    if (is_string($real) && $real != '' && isset($points[$real]))
        return true;

    $parent = @realpath(dirname($path));
    if (is_string($parent) && $parent != '')
    {
        $resolved = rtrim($parent, '/') . '/' . basename($path);
        if (isset($points[$resolved]))
            return true;
    }

    return false;
}

function mf_status_lines($base)
{
    $lines = array();

    if ($base == '')
    {
        $lines[] = 'Папка назначения: не найдена.';
        $lines[] = 'Подключите накопитель — папка dune будет создана автоматически.';
        return $lines;
    }

    $lines[] = 'Папка назначения: ' . $base;
    if (!is_dir($base))
        $lines[] = '(папка будет создана при монтировании)';

    /*
     * Состояние спрашиваем у root-сценария: монтирование выполняется
     * через dunehd_service, и PHP может видеть другой mount namespace.
     */
    $state = mf_query_state($base);
    $points = ($state === null) ? mf_mount_points() : array();
    $mounted = 0;
    $total = 0;

    foreach (explode(' ', MF_FOLDERS) as $name)
    {
        if ($name == '')
            continue;

        $total++;
        $dst = $base . '/' . $name;
        $is_mounted = ($state !== null)
            ? !empty($state[$name])
            : mf_is_mounted_path($dst, $points);

        if ($is_mounted)
        {
            $mounted++;
            $lines[] = '  [+] ' . $name;
        }
        else
        {
            $lines[] = '  [-] ' . $name . ' - не смонтировано';
        }
    }

    $lines[] = 'Смонтировано ' . $mounted . ' из ' . $total . '.';
    return $lines;
}

/* ------------------------------------------------------------------ */
/* Построение экранов и действий                                       */
/* ------------------------------------------------------------------ */

function mf_input_action($control_id)
{
    return array(
        GuiAction::handler_string_id => PLUGIN_HANDLE_USER_INPUT_ACTION_ID,
        GuiAction::caption => null,
        GuiAction::data => null,
        GuiAction::params => array(
            'handler_id' => MF_PLUGIN_NAME,
            'control_id' => $control_id,
        ),
    );
}

function mf_label_def($name, $caption, $max_lines)
{
    return array(
        GuiControlDef::name => $name,
        GuiControlDef::title => null,
        GuiControlDef::kind => GUI_CONTROL_LABEL,
        GuiControlDef::specific_def => array(
            GuiLabelDef::caption => $caption,
        ),
        GuiControlDef::params => array(
            'max_lines' => $max_lines,
            'lines_vgap' => 4,
        ),
    );
}

function mf_vgap_def($value)
{
    return array(
        GuiControlDef::kind => GUI_CONTROL_VGAP,
        GuiControlDef::specific_def => array(
            GuiVGapDef::vgap => $value,
        ),
    );
}

function mf_button_def($control_id, $caption, $width)
{
    return array(
        GuiControlDef::name => $control_id,
        GuiControlDef::title => null,
        GuiControlDef::kind => GUI_CONTROL_BUTTON,
        GuiControlDef::specific_def => array(
            GuiButtonDef::caption => $caption,
            GuiButtonDef::width => $width,
            GuiButtonDef::push_action => mf_input_action($control_id),
        ),
        GuiControlDef::params => array(
            'button_caption_centered' => true,
        ),
    );
}

function mf_control_defs()
{
    $base = mf_resolve_base();
    $status = implode("\n", mf_status_lines($base));

    $defs = array();
    $defs[] = mf_label_def('status', $status, 12);
    $defs[] = mf_vgap_def(24);
    $defs[] = mf_button_def('mount', 'Монтировать папки', 700);
    $defs[] = mf_button_def('umount', 'Демонтировать папки', 700);
    $defs[] = mf_button_def('refresh', 'Обновить состояние', 700);

    return $defs;
}

function mf_folder_view()
{
    return array(
        PluginFolderView::view_kind => PLUGIN_FOLDER_VIEW_CONTROLS,
        PluginFolderView::multiple_views_supported => false,
        PluginFolderView::data => array(
            PluginControlsFolderView::defs => mf_control_defs(),
            PluginControlsFolderView::initial_sel_ndx => -1,
            PluginControlsFolderView::params => array(
                PluginFolderViewParams::paint_path_box => true,
                PluginFolderViewParams::paint_content_box_background => true,
            ),
        ),
    );
}

function mf_close_dialog_action()
{
    return array(
        GuiAction::handler_string_id => CLOSE_DIALOG_AND_RUN_ACTION_ID,
        GuiAction::caption => null,
        GuiAction::data => array(
            CloseDialogAndRunActionData::post_action => null,
        ),
        GuiAction::params => null,
    );
}

function mf_show_dialog($title, $lines)
{
    $defs = array();
    $defs[] = mf_label_def('message', implode("\n", $lines), count($lines) + 2);
    $defs[] = mf_vgap_def(24);
    $defs[] = array(
        GuiControlDef::name => 'ok',
        GuiControlDef::title => null,
        GuiControlDef::kind => GUI_CONTROL_BUTTON,
        GuiControlDef::specific_def => array(
            GuiButtonDef::caption => 'OK',
            GuiButtonDef::width => 300,
            GuiButtonDef::push_action => mf_close_dialog_action(),
        ),
        GuiControlDef::params => array(
            'button_caption_centered' => true,
        ),
    );

    return array(
        GuiAction::handler_string_id => SHOW_DIALOG_ACTION_ID,
        GuiAction::caption => null,
        GuiAction::data => array(
            ShowDialogActionData::title => $title,
            ShowDialogActionData::defs => $defs,
            ShowDialogActionData::close_by_return => true,
            ShowDialogActionData::preferred_width => 1000,
        ),
        GuiAction::params => null,
    );
}

function mf_reset_action($post_action)
{
    $data = array(
        ResetControlsActionData::defs => mf_control_defs(),
        ResetControlsActionData::initial_sel_ndx => -1,
    );
    if ($post_action !== null)
        $data[ResetControlsActionData::post_action] = $post_action;

    return array(
        GuiAction::handler_string_id => RESET_CONTROLS_ACTION_ID,
        GuiAction::caption => null,
        GuiAction::data => $data,
        GuiAction::params => null,
    );
}

/* ------------------------------------------------------------------ */
/* Выполнение команды монтирования                                     */
/* ------------------------------------------------------------------ */

function mf_detail_line($name, $state, $info)
{
    $states = array(
        'ok' => 'OK',
        'skip' => 'пропущено',
        'err' => 'ОШИБКА',
    );
    $state_text = isset($states[$state]) ? $states[$state] : $state;

    $info = trim($info);
    if ($info != '')
        return $name . ': ' . $state_text . ' (' . mf_short_text($info, 100) . ')';

    return $name . ': ' . $state_text;
}

function mf_parse_output($action, $out)
{
    $details = array();
    $ok = 0;
    $skip = 0;
    $fail = 0;
    $got_summary = false;

    if (is_string($out))
    {
        foreach (explode("\n", $out) as $raw)
        {
            $line = trim($raw);
            if ($line == '')
                continue;

            if (strpos($line, 'DETAIL|') === 0)
            {
                $p = explode('|', $line, 4);
                if (count($p) == 4)
                    $details[] = mf_detail_line($p[1], $p[2], $p[3]);
            }
            else if (strpos($line, 'SUMMARY|') === 0)
            {
                $p = explode('|', $line);
                if (count($p) >= 4)
                {
                    $ok = (int)$p[1];
                    $skip = (int)$p[2];
                    $fail = (int)$p[3];
                    $got_summary = true;
                }
            }
        }
    }

    $verb = ($action == 'umount') ? 'Демонтирование' : 'Монтирование';

    if (!$got_summary)
    {
        return array(
            $verb . ': ошибка',
            array(
                'Сценарий не вернул результат.',
                'Проверьте, что прошивка Android и есть /system/dunehd/dunehd_service.',
            ),
        );
    }

    if ($fail > 0)
        $title = $verb . ': выполнено с ошибками';
    else if ($ok > 0)
        $title = $verb . ': готово';
    else
        $title = $verb . ': без изменений';

    $lines = array();
    $lines[] = 'Успешно: ' . $ok . ', пропущено: ' . $skip . ', ошибок: ' . $fail . '.';

    foreach ($details as $detail)
        $lines[] = $detail;

    return array($title, $lines);
}

function mf_script_path()
{
    $install = mf_install_dir();
    $candidates = array(
        $install . '/mount_folders.sh',
        $install . '/bin/mount_folders.sh',
        $install . '/bin\\mount_folders.sh',
    );

    foreach ($candidates as $path)
    {
        if (is_file($path))
            return $path;
    }

    return '';
}

function mf_run_script_raw($action, $base)
{
    $script = mf_script_path();
    if ($script == '')
        return null;

    $prefix = mf_fs_prefix();

    $cmd = '/system/dunehd/dunehd_service do sh '
        . escapeshellarg($script) . ' ' . $action . ' '
        . escapeshellarg($prefix) . ' ' . escapeshellarg($base)
        . ' 2>&1';

    mf_log('exec: ' . $cmd);
    $out = shell_exec($cmd);
    mf_log('output: ' . (is_string($out) ? $out : '(null)'));

    return is_string($out) ? $out : null;
}

/*
 * Состояние папок по данным root-сценария.
 * Возвращает array('flashdata' => true, ...) или null, если узнать не удалось.
 */
function mf_query_state($base)
{
    if ($base == '')
        return null;

    $out = mf_run_script_raw('status', $base);
    if ($out === null)
        return null;

    $state = array();
    $found = false;

    foreach (explode("\n", $out) as $raw)
    {
        $line = trim($raw);
        if (strpos($line, 'STATE|') !== 0)
            continue;

        $p = explode('|', $line, 3);
        if (count($p) != 3)
            continue;

        $state[$p[1]] = ((int)$p[2] === 1);
        $found = true;
    }

    return $found ? $state : null;
}

function mf_run_action($action, $base)
{
    if (mf_script_path() == '')
    {
        return array(
            'Ошибка',
            array(
                'Не найден сценарий mount_folders.sh.',
                'Каталог плагина:',
                mf_install_dir(),
            ),
        );
    }

    $out = mf_run_script_raw($action, $base);
    if ($out === null)
    {
        return array(
            'Ошибка',
            array(
                'Не удалось выполнить сценарий монтирования.',
                'Проверьте /system/dunehd/dunehd_service.',
            ),
        );
    }

    return mf_parse_output($action, $out);
}

function mf_handle_user_input($input)
{
    $control_id = '';
    if (is_object($input) && isset($input->control_id))
        $control_id = $input->control_id;

    mf_log('handle_user_input control_id=' . $control_id);

    if ($control_id == 'refresh')
        return mf_reset_action(null);

    if ($control_id == 'mount' || $control_id == 'umount')
    {
        $base = mf_resolve_base();
        if ($base == '')
        {
            return mf_show_dialog(
                'Монтирование папок',
                array(
                    'Не найден подключённый накопитель.',
                    'Подключите накопитель — папка dune будет создана автоматически.',
                )
            );
        }

        mf_save_base($base);
        $result = mf_run_action($control_id, $base);

        return mf_reset_action(mf_show_dialog($result[0], $result[1]));
    }

    mf_log('неизвестный control_id: ' . $control_id);
    return null;
}

/* ------------------------------------------------------------------ */
/* Точка входа плагина                                                 */
/* ------------------------------------------------------------------ */

class MountFoldersFw extends DunePluginFw
{
    public function call_plugin($call_ctx_json)
    {
        $ctx = json_decode($call_ctx_json);

        $op = (is_object($ctx) && isset($ctx->op_type_code)) ? $ctx->op_type_code : '';
        $in = (is_object($ctx) && isset($ctx->input_data)) ? $ctx->input_data : null;

        $data = null;
        $data_type = null;

        if ($op === PLUGIN_OP_GET_FOLDER_VIEW)
        {
            $data = mf_folder_view();
            $data_type = PLUGIN_OUT_DATA_PLUGIN_FOLDER_VIEW;
        }
        else if ($op === PLUGIN_OP_HANDLE_USER_INPUT)
        {
            $data = mf_handle_user_input($in);
            $data_type = PLUGIN_OUT_DATA_GUI_ACTION;
        }
        else
        {
            mf_log('unsupported op: ' . $op);
        }

        $out = array(
            PluginOutputData::has_data => !is_null($data),
            PluginOutputData::plugin_cookies =>
                (is_object($ctx) && isset($ctx->plugin_cookies)) ? $ctx->plugin_cookies : null,
            PluginOutputData::is_error => false,
            PluginOutputData::error_action => null,
        );

        if (!is_null($data))
        {
            $out[PluginOutputData::data_type] = $data_type;
            $out[PluginOutputData::data] = $data;
        }

        return json_encode($out);
    }
}

DunePluginFw::$instance = new MountFoldersFw();
?>

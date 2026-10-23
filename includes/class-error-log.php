<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

/**
 * Tools › Error log: the last lines of PHP's error log, for administrators.
 *
 * The log should live outside the public folder (WP_DEBUG_LOG set to a path
 * such as /home/<account>/gps-logs/wp-debug.log in wp-config.php); this
 * screen is how it is read then. Read only: it never changes or deletes it.
 */
class Error_Log {

    const LINES = 300;

    public static function init() {
        add_action('admin_menu', [__CLASS__, 'menu'], 40);
    }

    public static function menu() {
        add_submenu_page('gps-dashboard', __('Error log', 'gps-courses'), __('Error log', 'gps-courses'), 'manage_options', 'gps-error-log', [__CLASS__, 'render']);
    }

    /** The file PHP writes to, '' when there is none. */
    public static function path() {
        $path = (string) ini_get('error_log');
        return ('' !== $path && @is_file($path) && @is_readable($path)) ? $path : '';
    }

    /** Whether the log can be downloaded from the web (it is under the site's folder). */
    public static function is_public($path) {
        $path = wp_normalize_path($path);
        return '' !== $path && 0 === strpos($path, wp_normalize_path(ABSPATH));
    }

    /** Last $n lines without reading a large file whole. */
    protected static function tail($path, $n) {
        $fh = @fopen($path, 'rb');
        if (!$fh) {
            return [];
        }
        $size  = filesize($path);
        $chunk = 8192;
        $data  = '';
        $pos   = $size;
        while ($pos > 0 && substr_count($data, "\n") <= $n) {
            $read = (int) min($chunk, $pos);
            $pos -= $read;
            fseek($fh, $pos);
            $data = fread($fh, $read) . $data;
        }
        fclose($fh);
        $lines = preg_split('/\r?\n/', rtrim($data));
        return array_slice($lines, -$n);
    }

    public static function render() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to view this page.', 'gps-courses'));
        }
        $only_gps = !isset($_GET['all']);
        $path     = self::path();
        ?>
        <div class="wrap gps-tools-wrap">
            <div id="gps-settings" class="gps-tools gps-el">
                <header class="gps-tl-header">
                    <h1 class="gps-set-h1"><?php esc_html_e('Error log', 'gps-courses'); ?></h1>
                    <p class="gps-tl-lead"><?php esc_html_e('The last lines of the PHP error log. Read only: this screen never changes or deletes the file.', 'gps-courses'); ?></p>
                </header>
                <hr class="wp-header-end">

            <?php if ('' === $path) : ?>
                <section class="gps-set-card gps-tl-card">
                    <p class="gps-tl-note is-info"><?php esc_html_e('No error log file is configured or it cannot be read.', 'gps-courses'); ?></p>
                </section>
            <?php else :
                $lines = self::tail($path, $only_gps ? self::LINES * 10 : self::LINES);
                if ($only_gps) {
                    $lines = array_slice(array_values(array_filter($lines, function ($l) {
                        return false !== stripos($l, 'gps-courses') || false !== stripos($l, 'GPS ');
                    })), -self::LINES);
                }
                ?>
                <?php if (self::is_public($path)) : ?>
                    <p class="gps-tl-note is-bad"><strong><?php esc_html_e('This log is inside the public site folder: anyone who knows the URL can download it.', 'gps-courses'); ?></strong> <?php esc_html_e('Set WP_DEBUG_LOG to a path outside public_html in wp-config.php and delete the old file.', 'gps-courses'); ?></p>
                <?php endif; ?>
                <section class="gps-set-card gps-tl-card" aria-labelledby="gps-el-h">
                    <div class="gps-tl-card__head">
                        <h2 id="gps-el-h"><?php esc_html_e('Latest entries', 'gps-courses'); ?></h2>
                        <p><?php printf(esc_html__('Newest at the bottom. Showing up to %d lines.', 'gps-courses'), self::LINES); ?></p>
                    </div>
                    <p class="gps-tl-meta">
                        <span><?php printf(esc_html__('File: %1$s (%2$s)', 'gps-courses'), '<code>' . esc_html($path) . '</code>', esc_html(size_format(filesize($path)))); ?></span>
                        <?php if ($only_gps) : ?>
                            <a href="<?php echo esc_url(add_query_arg('all', '1')); ?>"><?php esc_html_e('Show every line', 'gps-courses'); ?></a>
                        <?php else : ?>
                            <a href="<?php echo esc_url(remove_query_arg('all')); ?>"><?php esc_html_e('Only GPS Courses lines', 'gps-courses'); ?></a>
                        <?php endif; ?>
                    </p>
                    <pre class="gps-tl-log" tabindex="0"><?php
                    foreach ($lines as $line) {
                        $class = preg_match('/Fatal|Uncaught/', $line) ? 'is-fatal' : (preg_match('/Warning/', $line) ? 'is-warning' : '');
                        echo '<span class="' . esc_attr($class) . '">' . esc_html($line) . "</span>\n";
                    }
                    if (!$lines) {
                        esc_html_e('No lines to show.', 'gps-courses');
                    }
                    ?></pre>
                </section>
            <?php endif; ?>
            </div>
        </div>
        <?php
    }
}

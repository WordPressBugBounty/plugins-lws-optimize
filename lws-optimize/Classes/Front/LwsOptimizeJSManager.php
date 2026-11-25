<?php

namespace Lws\Classes\Front;

use MatthiasMullie\Minify;


/**
 * Manage the minification and combination of CSS files.
 * Mostly a fork of WPFC. The main difference come from the way files are modified, by using Matthias Mullie library
 */
class LwsOptimizeJSManager
{
    // phpcs:disable WordPress.WP.EnqueuedResources.NonEnqueuedScript,WordPress.WP.AlternativeFunctions.file_system_operations_mkdir,WordPress.WP.AlternativeFunctions.file_system_operations_touch -- this entire class rewrites <script> tags already present in the rendered HTML output buffer (combining/minifying/deferring them); that's output post-processing, not asset registration, so it cannot go through wp_enqueue_script(). It also writes the combined JS files to the cache directory on the front-end request hot path, so WP_Filesystem is not appropriate.
    private $content;
    private $content_directory;
    private $excluded_scripts;
    private $minify = false;

    public $files = ['file' => 0, 'size' => 0];

    public function __construct($content, $minify = false)
    {
        // Get the page content and the PATH to the cache directory as well as creating it if needed
        $this->content = $content;
        $this->content_directory = $GLOBALS['lws_optimize']->lwsop_get_content_directory("cache-js/");

        $this->_set_excluded();
        $this->minify = $minify;

        if (!is_dir($this->content_directory)) {
            mkdir($this->content_directory, 0755, true);
            // Without this, combined/minified JS only inherits the site-wide
            // mod_expires rule (no "public"/CDN-Cache-Control), so the LWS CDN
            // treats every request as a MISS. See lwsop_write_static_assets_cdn_htaccess().
            $GLOBALS['lws_optimize']->lwsop_write_static_assets_cdn_htaccess($GLOBALS['lws_optimize']->lwsop_get_cache_cdn_date());
        }
    }

    /**
     * Combine all <link> tags into fewer files to speed up loading times and reducing the weight of the page
     */
    public function combine_js_update()
    {
        if (empty($this->content)) {
            return false;
        }

        // Get all <script> tags
        preg_match_all("/(<script\s*.*?<\/script>)/xs", $this->content, $matches);

        $current_scripts = [];
        $ids = "";
        $last_removed_src = null; // src of the last script whose placeholder comment was inserted

        $elements = $matches[0];

        // Loop through each tag
        foreach ($elements as $key => $element) {
            if (substr($element, 0, 7) == "<script") {

                preg_match("/src\=[\'\"]([^\'\"]+)[\'\"]/", $element, $src);
                preg_match("/id\=[\'\"]([^\'\"]+)[\'\"]/", $element, $id);


                // Ignore <script> tags with type="module"
                preg_match('/type\s*=\s*[\'"]([^\'"]+)[\'"]/', $element, $type_match);
                $script_type = isset($type_match[1]) ? strtolower(trim($type_match[1])) : '';
                if ($script_type === 'module') {
                    continue;
                }

                $src = $src[1] ?? "";
                $id = $id[1] ?? "";

                $id = trim($id);
                $src = trim($src);

                // Check if script ID contains 'bootstrap' or 'jquery' and ignore
                if (
                    !empty($id) && (
                        stripos($id, 'bootstrap') !== false ||
                        stripos($id, 'jquery') !== false ||
                        stripos($id, 'fluent-booking-public-js') !== false
                    )
                ) {
                    $file_result = $this->combine_current_js($current_scripts);
                    if (!empty($file_result['final_url']) && $file_result['final_url'] !== false) {
                        $newLink = "<script id='$ids' type='text/javascript' src='{$file_result['final_url']}'></script>";

                        // Handle problematic files
                        $old_scripts = '';
                        foreach ($file_result['problematic'] as $problem_file) {
                            $old_scripts .= "<script type='text/javascript' src='$problem_file'></script>\n";
                        }

                        $this->content = str_replace($element, "$old_scripts$newLink $element", $this->content);
                    }

                    $current_scripts = [];
                    $ids = "";
                    continue;
                }

                if (empty($src) || !str_contains($src, ".js") || $this->check_for_exclusion($src, "combine")) {
                    $file_result = $this->combine_current_js($current_scripts);
                    if (!empty($file_result['final_url']) && $file_result['final_url'] !== false) {
                        $newLink = "<script id='$ids' type='text/javascript' src='{$file_result['final_url']}'></script>";

                        // Handle problematic files
                        $old_scripts = '';
                        foreach ($file_result['problematic'] as $problem_file) {
                            $old_scripts .= "<script type='text/javascript' src='$problem_file'></script>\n";
                        }

                        $this->content = str_replace($element, "$old_scripts$newLink $element", $this->content);
                    }

                    $current_scripts = [];
                    $ids = "";
                    continue;
                }

                $current_scripts[] = $src;
                $ids .= " " . $id;
                $this->content = str_replace($element, "<!-- Removed $src-->", $this->content);
                $last_removed_src = $src;
            }

            // If we reached the last script, add what is currently in the array to the DOM
            if ($key + 1 == count($elements)) {
                $file_result = $this->combine_current_js($current_scripts);
                if (!empty($file_result['final_url']) && $file_result['final_url'] !== false) {
                    $newLink = "<script id='$ids' type='text/javascript' src='{$file_result['final_url']}'></script>";

                    // Handle problematic files
                    $old_scripts = '';
                    foreach ($file_result['problematic'] as $problem_file) {
                        $old_scripts .= "<script type='text/javascript' src='$problem_file'></script>\n";
                    }

                    if ($last_removed_src !== null) {
                        $this->content = str_replace(
                            "<!-- Removed $last_removed_src-->",
                            "<!-- Removed $last_removed_src -->\n$old_scripts$newLink",
                            $this->content
                        );
                    }
                }
            }
        }

        return ['html' => $this->content, 'files' => $this->files];
    }

    public function endify_scripts()
    {
        preg_match_all("/(<script\s*.*?<\/script>)/xs", $this->content, $matches);

        $elements = $matches[0];

        $this->content = preg_replace("/(<script\s*.*?<\/script>)/xs", '', $this->content);
        $this->content = str_replace('</body>', implode(' ', $elements) . '</body>', $this->content);
        return $this->content;
    }

    public function combine_current_js(array $scripts)
    {
        $problematic_files = [];

        if (empty($scripts)) {
            return ['final_url' => false, 'problematic' => []];
        }

        if (!is_dir($this->content_directory)) {
            mkdir($this->content_directory, 0755, true);
        }

        if (is_dir($this->content_directory)) {
            $retry_needed = false;

            do {
                $retry_needed = false;
                $minify = new Minify\JS();
                $full_content = "";
                $name = "";

                // Add each JS file to the minifier
                foreach ($scripts as $script) {
                    // Skip files that caused issues in previous attempts
                    if (in_array($script, $problematic_files)) {
                        continue;
                    }

                    $file_path = $script;
                    $file_path = str_replace(get_site_url() . "/", ABSPATH, $file_path);
                    $file_path = explode("?", $file_path)[0];

                    // If path starts with "//", handle protocol-relative URLs
                    if (substr($file_path, 0, 2) === "//") {
                        $file_path = substr($file_path, 2);
                        // Add http: or https: based on site settings
                        $file_path = (is_ssl() ? 'https:' : 'http:') . '//' . $file_path;
                        $file_path = str_replace(get_site_url() . "/", ABSPATH, $file_path);
                    }

                    // Handle remote URLs (like CDN content)
                    if (strpos($file_path, 'http') === 0) {
                        $content = @file_get_contents($file_path);
                        if ($content !== false) {
                            // Ensure proper JavaScript termination
                            $processed_content = $this->ensureProperJSTermination($content);

                            if ($this->minify) {
                                // Replace both http:// and https:// with their escaped versions
                                $processed_content = preg_replace('#http://#', 'http:\/\/', $processed_content);
                                $processed_content = preg_replace('#https://#', 'https:\/\/', $processed_content);
                                $minify->add($processed_content);
                            } else {
                                $full_content .= "\n/* Source: $script */\n" . $processed_content;
                            }
                            $name = base_convert(crc32($name . $script), 20, 36);
                        } else {
                            // If we can't fetch the remote file, add it to problematic files
                            $problematic_files[] = $script;
                            $retry_needed = true;
                            $GLOBALS['lws_optimize']->lwsop_debug_log('LwsOptimize: Could not fetch remote JS file: ' . $file_path);
                            continue;
                        }
                    } else {
                        // Guard against path traversal / arbitrary file read
                        $real_file_path = realpath($file_path);
                        if ($real_file_path === false || strpos($real_file_path, realpath(ABSPATH)) !== 0 || strtolower(pathinfo($real_file_path, PATHINFO_EXTENSION)) !== 'js') {
                            $problematic_files[] = $script;
                            $retry_needed = true;
                            continue;
                        }
                        $file_path = $real_file_path;

                        if (file_exists($file_path)) {
                            $content = file_get_contents($file_path);

                            // Ensure proper JavaScript termination
                            $processed_content = $this->ensureProperJSTermination($content);

                            if ($this->minify) {
                                // Replace both http:// and https:// with their escaped versions
                                $processed_content = preg_replace('#http://#', 'http:\/\/', $processed_content);
                                $processed_content = preg_replace('#https://#', 'https:\/\/', $processed_content);
                                $minify->add($processed_content);
                            } else {
                                $full_content .= "\n/* Source: $script */\n" . $processed_content;
                            }
                            $name = base_convert(crc32($name . $script), 20, 36);

                        } else {
                            $problematic_files[] = $script;
                            $retry_needed = true;
                            $GLOBALS['lws_optimize']->lwsop_debug_log('LwsOptimize: Could not find JS file: ' . $file_path);
                            continue;
                        }
                    }
                }

                if (empty($name)) {
                    continue;
                }

                $path = $GLOBALS['lws_optimize']->lwsop_get_content_directory("cache-js/$name.min.js");
                $path_url = str_replace(ABSPATH, get_site_url() . "/", $path);

                // Do not add into cache if the file already exists
                $add_cache = false;
                if (!file_exists($path)) {
                    $add_cache = true;
                    // Ensure the directory exists before creating the file
                    $dir = dirname($path);
                    if (!is_dir($dir)) {
                        mkdir($dir, 0755, true);
                    }
                    if (!file_exists($path)) {
                        touch($path);
                    }
                } else {
                    // File already exists with identical content (CRC32 hash name) — skip regeneration to preserve Last-Modified
                    return ['final_url' => $path_url, 'problematic' => $problematic_files];
                }

                // Minify and combine all files into one, saved in $path
                try {
                    if ($this->minify && $minify->minify($path) && file_exists($path)) {
                        if ($add_cache) {
                            $this->files['file'] += 1;
                            $this->files['size'] += filesize($path) ?? 0;
                        }

                        $combined_content = @file_get_contents($path);
                        if ($combined_content) {
                            $combined_content = preg_replace('#https:\\\\/\\\\/#', 'https://', $combined_content);
                            $combined_content = preg_replace('#http:\\\\/\\\\/#', 'http://', $combined_content);
                            file_put_contents($path, $combined_content);
                        }

                        return ['final_url' => $path_url, 'problematic' => $problematic_files];
                    } else {
                        // Save the combined content without minification
                        file_put_contents($path, $full_content);
                        if (file_exists($path)) {
                            if ($add_cache) {
                                $this->files['file'] += 1;
                                $this->files['size'] += filesize($path) ?? 0;
                            }

                            return ['final_url' => $path_url, 'problematic' => $problematic_files];
                        }
                        // If we couldn't save the file, return false
                        return ['final_url' => false, 'problematic' => $problematic_files];
                    }
                } catch (\Exception $e) {
                    // Log the error
                    $GLOBALS['lws_optimize']->lwsop_debug_log('LwsOptimize JS Error: ' . $e->getMessage());

                    // Try to identify problematic file if possible
                    if (preg_match('/Failed to (import|parse) file "([^"]+)"/', $e->getMessage(), $matches)) {
                        $problem_file = $matches[2];

                        // Find which script corresponds to this file
                        foreach ($scripts as $script) {
                            $file_path = str_replace(get_site_url() . "/", ABSPATH, $script);
                            $file_path = explode("?", $file_path)[0];

                            if (strpos($problem_file, $file_path) !== false || strpos($file_path, $problem_file) !== false) {
                                $problematic_files[] = $script;
                                $retry_needed = true;
                                $GLOBALS['lws_optimize']->lwsop_debug_log('LwsOptimize: Removed problematic JS file from combination: ' . $script);
                                break;
                            }
                        }

                        // If we couldn't identify the exact file, try with a more generic pattern
                        if (!$retry_needed && preg_match('/([^\/]+\.js)/', $problem_file, $js_matches)) {
                            $js_file = $js_matches[1];
                            foreach ($scripts as $script) {
                                if (strpos($script, $js_file) !== false) {
                                    $problematic_files[] = $script;
                                    $retry_needed = true;
                                    $GLOBALS['lws_optimize']->lwsop_debug_log('LwsOptimize: Removed problematic JS file from combination (pattern match): ' . $script);
                                    break;
                                }
                            }
                        }
                    }

                    // If we've already excluded all files, stop retrying
                    if (count($problematic_files) >= count($scripts)) {
                        $GLOBALS['lws_optimize']->lwsop_debug_log('LwsOptimize: All JS files caused errors, aborting combination.');
                        return ['final_url' => false, 'problematic' => $problematic_files];
                    }

                    // If no files were identified as problematic in this iteration, exit the loop
                    if (!$retry_needed) {
                        $GLOBALS['lws_optimize']->lwsop_debug_log('LwsOptimize: Could not identify problematic JS file, aborting combination.');
                        return ['final_url' => false, 'problematic' => $problematic_files];
                    }
                }
            } while ($retry_needed && count($problematic_files) < count($scripts));
        }

        return ['final_url' => false, 'problematic' => $problematic_files];
    }

    /**
     * Minify all CSS links found in the $this->content page and return the page with the changes
     */
    public function minify_js()
    {
        if (empty($this->content)) {
            return false;
        }

        // Get all <script> tags
        preg_match_all("/<script\s*.*?<\/script>/xs", $this->content, $matches);

        $elements = $matches[0];
        // Loop through the <script>, get their attributes and verify if we have to minify them
        // Then we minify it and replace the old URL by the minified one
        foreach ($elements as $element) {
            unset($temp_file); // prevent stale remote temp path from leaking into local-file iterations
            if (substr($element, 0, 7) == "<script") {
                preg_match("/src\=[\'\"]([^\'\"]+)[\'\"]/", $element, $href);
                $href = $href[1] ?? "";
                $href = trim($href);

                // Check if file is already minified
                if (preg_match('/(\.min\.js|\.min-[\w\d]+\.js)(\?.*)?$/i', $href)) {
                    continue; // Skip already minified files
                }

                // Get the script ID if available
                preg_match("/id\=[\'\"]([^\'\"]+)[\'\"]/", $element, $id);
                $script_id = $id[1] ?? "";
                $script_id = trim($script_id);

                // Skip if ID contains bootstrap or jquery
                if (
                    !empty($script_id) && (
                        stripos($script_id, 'bootstrap') !== false ||
                        stripos($script_id, 'jquery') !== false ||
                        stripos($script_id, 'fluent-booking-public-js') !== false
                    )
                ) {
                    continue;
                }

                if (empty($href)) {
                    continue;
                }

                if ($this->check_for_exclusion($href, "minify")) {
                    continue;
                }

                $name = base_convert(crc32($href), 20, 36);

                if (empty($name)) {
                    continue;
                }

                $file_path = $href;
                $file_path = str_replace(get_site_url() . "/", ABSPATH, $file_path);
                $file_path = explode("?", $file_path)[0];

                // Handle protocol-relative URLs
                if (substr($file_path, 0, 2) === "//") {
                    $file_path = substr($file_path, 2);
                    // Add http: or https: based on site settings
                    $file_path = (is_ssl() ? 'https:' : 'http:') . '//' . $file_path;
                    $file_path = str_replace(get_site_url() . "/", ABSPATH, $file_path);
                }

                // Guard against path traversal / arbitrary file read (local files only)
                if (strpos($file_path, 'http') !== 0) {
                    $real_file_path = realpath($file_path);
                    if ($real_file_path === false || strpos($real_file_path, realpath(ABSPATH)) !== 0 || strtolower(pathinfo($real_file_path, PATHINFO_EXTENSION)) !== 'js') {
                        continue;
                    }
                    $file_path = $real_file_path;
                }

                // Handle remote URLs
                if (strpos($file_path, 'http') === 0) {
                    $content = @file_get_contents($file_path);
                    if ($content === false) {
                        $GLOBALS['lws_optimize']->lwsop_debug_log('LwsOptimize: Could not fetch remote JS file for minification: ' . $file_path);
                        continue;
                    }

                    $temp_file = tempnam(sys_get_temp_dir(), 'lwsjs_');
                    file_put_contents($temp_file, $content);
                    $file_path = $temp_file;
                } else if (!file_exists($file_path)) {
                    $GLOBALS['lws_optimize']->lwsop_debug_log('LwsOptimize: JS file does not exist for minification: ' . $file_path);
                    continue;
                }

                $path = $GLOBALS['lws_optimize']->lwsop_get_content_directory("cache-js/$name.min.js");
                $path_url = str_replace(ABSPATH, get_site_url() . "/", $path);

                // Do not add into cache if the file already exists
                $add_cache = false;
                if (!file_exists($path)) {
                    $add_cache = true;
                    // Ensure the directory exists before creating the file
                    $dir = dirname($path);
                    if (!is_dir($dir)) {
                        mkdir($dir, 0755, true);
                    }
                    if (!file_exists($path)) {
                        touch($path);
                    }
                } else {
                    // File already exists with identical content (CRC32 hash name) — skip regeneration to preserve Last-Modified
                    if (isset($temp_file) && file_exists($temp_file)) {
                        wp_delete_file($temp_file);
                    }
                    $newLink = preg_replace("/src\=[\'\"]([^\'\"]+)[\'\"]/", "src='$path_url'", $element);
                    $newLink = "<!-- Source: $href -->\n" . $newLink;
                    $this->content = str_replace($element, $newLink, $this->content);
                    continue;
                }

                try {
                    // Read and validate JavaScript content first
                    $js_content = '';
                    if (strpos($file_path, 'http') === 0) {
                        $js_content = @file_get_contents($file_path);
                    } else {
                        $js_content = file_exists($file_path) ? file_get_contents($file_path) : '';
                    }

                    // Ensure proper JavaScript termination
                    $processed_content = $this->ensureProperJSTermination($js_content);

                    // Replace both http:// and https:// with their escaped versions
                    $processed_content = preg_replace('#http://#', 'http:\/\/', $processed_content);
                    $processed_content = preg_replace('#https://#', 'https:\/\/', $processed_content);

                    // Create temporary file with processed content
                    $temp_processed_file = $path . '.tmp';
                    file_put_contents($temp_processed_file, $processed_content);

                    $minify = new Minify\JS($temp_processed_file);

                    if ($minify->minify($path) && file_exists($path)) {

                        $combined_content = @file_get_contents($path);
                        if ($combined_content) {
                            $combined_content = preg_replace('#https:\\\\/\\\\/#', 'https://', $combined_content);
                            $combined_content = preg_replace('#http:\\\\/\\\\/#', 'http://', $combined_content);
                            file_put_contents($path, $combined_content);
                        }

                        if ($add_cache) {
                            $this->files['file'] += 1;
                            $this->files['size'] += filesize($path) ?? 0;
                        }

                        // Create a new script tag with the newly minified URL
                        // Replace the script src with the minified file and add a comment with the original source
                        $newLink = preg_replace("/src\=[\'\"]([^\'\"]+)[\'\"]/", "src='$path_url'", $element);
                        $newLink = "<!-- Source: $href -->\n" . $newLink;
                        $this->content = str_replace($element, $newLink, $this->content);
                    }

                    // Clean up temporary files
                    if (file_exists($temp_processed_file)) {
                        wp_delete_file($temp_processed_file);
                    }
                    if (isset($temp_file) && file_exists($temp_file)) {
                        wp_delete_file($temp_file);
                    }
                } catch (\Exception $e) {
                    $GLOBALS['lws_optimize']->lwsop_debug_log('LwsOptimize JS Minification Error: ' . $e->getMessage() . ' for file: ' . $href);

                    // Clean up temporary files on error
                    $temp_processed_file = $path . '.tmp';
                    if (file_exists($temp_processed_file)) {
                        wp_delete_file($temp_processed_file);
                    }
                    if (isset($temp_file) && file_exists($temp_file)) {
                        wp_delete_file($temp_file);
                    }
                }
            }
        }

        return ['html' => $this->content, 'files' => $this->files];
    }

    /**
     * Add the defer attribute to all <script> tags found in the $this->content page and return the page with the changes
     */
    public function defer_js()
    {
        if (empty($this->content)) {
            return false;
        }

        // Get all <script> tags
        preg_match_all("/<script\s*.*?<\/script>/xs", $this->content, $matches);

        $elements = $matches[0];
        // Loop through the <script>, get their attributes and verify if we have to defer them
        foreach ($elements as $element) {
            if (substr($element, 0, 7) == "<script") {
                // Check if the script already has defer or async attributes
                if (preg_match("/\s(defer|async)\s|(\s)(defer|async)([\s>])/i", $element)) {
                    continue; // Skip scripts that already have defer or async
                }

                preg_match("/src\=[\'\"]([^\'\"]+)[\'\"]/", $element, $href);
                $href = $href[1] ?? "";
                $href = trim($href);

                if (empty($href)) {
                    continue;
                }

                // Get the script ID if available
                preg_match("/id\=[\'\"]([^\'\"]+)[\'\"]/", $element, $id);
                $script_id = $id[1] ?? "";
                $script_id = trim($script_id);

                // Skip if ID contains bootstrap or jquery
                if (!empty($script_id) && (stripos($script_id, 'bootstrap') !== false || stripos($script_id, 'jquery') !== false)) {
                    continue;
                }

                if ($this->check_for_exclusion($href, "defer")) {
                    continue;
                }

                // Add defer attribute to the script tag
                $newElement = str_replace("<script", "<script defer", $element);
                $this->content = str_replace($element, $newElement, $this->content);
            }
        }

        return ['html' => $this->content, 'files' => $this->files];
    }

    /**
     * Stop scripts from being launched as long as the user has not made any action
     */
    public function delay_js_execution()
    {
        if (empty($this->content)) {
            return false;
        }

        // Get all <script> tags
        preg_match_all("/<script\s*.*?<\/script>/xs", $this->content, $matches);

        $elements = $matches[0];
        $has_delayed_scripts = false;

        // Script IDs/patterns that should never be delayed
        $wp_core_scripts = [
            'jquery',
            'bootstrap',
            'elementor',
            'divi',
            'fl-builder',
            'beaver-builder',
            'avada',
            'fusion',
            'wpbakery',
            'js_composer',
            'visual-composer',
            'themify',
            'king-composer',
            'modernizr',
            'wp-emoji',
            'wp-polyfill',
            'lws-optimize',
            'lws_op_',
            'recaptcha',
            'turnstile',
        ];

        // Now process all scripts
        foreach ($elements as $element) {
            if (substr($element, 0, 7) == "<script") {
                // Skip async/defer scripts — they are already non-blocking and must not be delayed further
                if (preg_match('/\b(async|defer)\b/i', $element)) {
                    continue;
                }

                // Only delay classic JavaScript: modules have their own deferred execution model, and other
                // types (text/template, application/ld+json, importmap...) are data blocks read by other scripts
                preg_match('/^<script[^>]*>/i', $element, $opening_tag);
                if (preg_match('/(?<![\w-])type\s*=\s*["\']?\s*([^"\'\s>;]+)/i', $opening_tag[0] ?? '', $type_match)) {
                    $js_types = ['text/javascript', 'application/javascript', 'application/x-javascript', 'text/ecmascript', 'application/ecmascript'];
                    if (!in_array(strtolower($type_match[1]), $js_types, true)) {
                        continue;
                    }
                }

                // Check if it's an external script
                preg_match("/src\=[\'\"]([^\'\"]+)[\'\"]/", $element, $href);
                $src = $href[1] ?? "";
                $src = trim($src);

                // Extract script id if it exists
                $script_id = '';
                preg_match("/id\=[\'\"]([^\'\"]+)[\'\"]/", $element, $id_match);
                if (!empty($id_match[1])) {
                    $script_id = trim($id_match[1]);
                }

                // Get any inline code
                preg_match("/<script[^>]*>(.*?)<\/script>/s", $element, $inline_code);
                $code = !empty($inline_code[1]) ? trim($inline_code[1]) : '';

                // Skip core/critical scripts by ID or src pattern
                $is_core_script = false;
                $haystack = $script_id . ' ' . $src;
                foreach ($wp_core_scripts as $core_script) {
                    if ($core_script !== '' && stripos($haystack, $core_script) !== false) {
                        $is_core_script = true;
                        break;
                    }
                }

                // Skip core scripts
                if ($is_core_script) {
                    continue;
                }

                if (!empty($src) && !$this->check_for_exclusion($src, "delay")) {
                    // Skip if already processed (would double-transform src=)
                    if (strpos($element, 'data-lwsdelay-src=') !== false) {
                        continue;
                    }

                    // Handle external scripts with src attribute.
                    // Use a word-boundary regex instead of str_replace('src=', ...) which
                    // would also match `src=` inside `data-lwsdelay-src=` on a second pass
                    // and produce `data-lwsdelay-data-lwsdelay-src=`.
                    $new_element = preg_replace('/(?<![\w-])src=/', 'data-lwsdelay-src=', $element, 1);

                    // Add class for script identification
                    $new_element = preg_match('/class=["\']([^"\']*)["\']/', $new_element)
                        ? preg_replace('/class=["\']([^"\']*)["\']/', 'class="$1 lws-delay-script"', $new_element)
                        : str_replace('<script', '<script class="lws-delay-script"', $new_element);

                    $this->content = str_replace($element, $new_element, $this->content);
                    $has_delayed_scripts = true;
                }
                // Handle inline scripts without src attribute
                else if (!empty($code) && empty($src)) {
                    // Skip configuration/localization scripts (wp_localize_script output, ajax vars, etc.)
                    if (strlen($code) < 50 && (strpos($code, 'var') === 0 || strpos($code, 'let') === 0 || strpos($code, 'const') === 0)) {
                        continue;
                    }

                    // Skip scripts that define ajax_var variables
                    if (strpos($code, 'ajax_var') !== false) {
                        continue;
                    }

                    // Skip scripts that manipulate CSS classes on <html> or <body> —
                    // these are the primary cause of "whole CSS broken" symptoms when delayed
                    if (
                        preg_match('/document\.(documentElement|body)\.className/i', $code) ||
                        preg_match('/document\.(documentElement|body)\.classList/i', $code) ||
                        preg_match('/\.classList\.(add|remove|toggle|replace)\s*\(/i', $code)
                    ) {
                        continue;
                    }

                    // Skip configuration objects (wp_localize_script, theme settings, etc.)
                    // Pattern: var/const/let identifier = { ... }; or window.X = { ... };
                    if (preg_match('/^(?:var|const|let)\s+\w+\s*=\s*[{\[]/i', $code) ||
                        preg_match('/^window\.\w+\s*=/i', $code)) {
                        continue;
                    }

                    // Skip jQuery document ready handlers and window load handlers as they already wait for DOM
                    if (
                        preg_match('/(jQuery|\\$)\\s*\\(\\s*document\\s*\\)\\s*\\.\\s*ready\\s*\\(/i', $code) ||
                        preg_match('/window\\s*\\.\\s*addEventListener\\s*\\(\\s*[\'"]load[\'"]/i', $code)
                    ) {
                        continue;
                    }

                    // Extract the script tag attributes
                    preg_match('/<script([^>]*)>/i', $element, $script_attrs);
                    $script_attributes = $script_attrs[1] ?? '';

                    // Create a new element with the script stored as a data attribute to avoid comment conflicts
                    $encoded_code = base64_encode($code);
                    $new_element = "<script" . $script_attributes . " class=\"lws-delay-script\" data-lwsdelay-inline=\"true\" data-lwsdelay-code=\"" .
                        $encoded_code . "\">/* LWS Delayed Inline Script */</script>";

                    $this->content = str_replace($element, $new_element, $this->content);
                    $has_delayed_scripts = true;
                }
            }
        }

        if (!$has_delayed_scripts) {
            return ['html' => $this->content, 'files' => $this->files];
        }

        // Build the delay script loader with improved sequential loading
        $delay_loader = "<script type='text/javascript'>
        document.addEventListener('DOMContentLoaded', function() {
            var scriptsActivated = false;
            var loadingQueue = [];
            var loadingInProgress = false;

            // Process next script in queue
            function processQueue() {
                if (loadingInProgress || loadingQueue.length === 0) {
                    return;
                }

                loadingInProgress = true;
                var nextScript = loadingQueue.shift();

                // Create the actual script element
                var newScript = document.createElement('script');
                // Copy attributes
                for (var i = 0; i < nextScript.attrs.length; i++) {
                    var attr = nextScript.attrs[i];
                    if (attr.name !== 'data-lwsdelay-src' &&
                        attr.name !== 'data-lwsdelay-inline' &&
                        attr.name !== 'data-lwsdelay-code' &&
                        attr.name !== 'class') {
                        newScript.setAttribute(attr.name, attr.value);
                    }
                }

                // Swap the placeholder for the real script in its original spot so the
                // DOM reverts to what it would have looked like without delaying, instead
                // of leaving the inert lws-delay-script marker behind forever.
                var originalNode = nextScript.node;
                var appendTarget = document.body || document.head;
                if (nextScript.isInline) {
                    newScript.textContent = nextScript.content;
                    if (originalNode && originalNode.parentNode) {
                        originalNode.parentNode.replaceChild(newScript, originalNode);
                    } else {
                        appendTarget.appendChild(newScript);
                    }
                    loadingInProgress = false;
                    setTimeout(processQueue, 0); // Process next immediately
                } else {
                    newScript.onload = newScript.onerror = function() {
                        loadingInProgress = false;
                        setTimeout(processQueue, 0); // Process next after load
                    };
                    newScript.src = nextScript.src;
                    if (originalNode && originalNode.parentNode) {
                        originalNode.parentNode.replaceChild(newScript, originalNode);
                    } else {
                        appendTarget.appendChild(newScript);
                    }
                }
            }

            var activateScripts = function() {
                if (scriptsActivated) return;
                scriptsActivated = true;
                document.body.classList.add('scripts-loaded');

                // Queue all scripts
                document.querySelectorAll('.lws-delay-script').forEach(function(script) {
                    if (script.hasAttribute('data-lwsdelay-src')) {
                        // External script
                        loadingQueue.push({
                            isInline: false,
                            src: script.getAttribute('data-lwsdelay-src'),
                            attrs: script.attributes,
                            node: script
                        });
                    } else if (script.hasAttribute('data-lwsdelay-inline')) {
                        // Inline script
                        var content = '';
                        if (script.hasAttribute('data-lwsdelay-code')) {
                            try {
                                // Decode the base64 content
                                content = atob(script.getAttribute('data-lwsdelay-code'));
                            } catch (e) {
                                console.error('LWS Optimize: Error decoding delayed script', e);
                            }
                        } else {
                            content = script.textContent;
                        }

                        loadingQueue.push({
                            isInline: true,
                            content: content,
                            attrs: script.attributes,
                            node: script
                        });
                    }
                });

                // Start processing queue
                processQueue();
            };

            // Add event listeners with passive option for better performance
            ['scroll', 'mousemove', 'touchstart', 'keydown', 'click'].forEach(function(e) {
                document.addEventListener(e, activateScripts, {passive: true, once: true});
            });
            // Fallback: Load scripts after 5 seconds even without user interaction
            setTimeout(activateScripts, 5000);
        });
        </script>";

        // Insert the loader script right before the closing </body> tag
        $this->content = str_replace('</body>', $delay_loader . "\n</body>", $this->content);

        return ['html' => $this->content, 'files' => $this->files];
    }


    private function _set_excluded()
    {
        // Collect all document.write(...) call sites so they can be excluded from combination.
        preg_match_all('/(document\.write\s*\([^)]*\))/xs', $this->content, $matches);
        $tags = $matches[0] ?? [];
        foreach (array_reverse($tags) as $text) {
            $this->excluded_scripts .= $text;
        }
    }

    public function lwsop_check_option(string $option)
    {
        $optimize_options = get_option('lws_optimize_config_array', []);
        try {
            if (empty($option) || $option === null) {
                return ['state' => "false", 'data' => []];
            }

            $option = sanitize_text_field($option);
            if (isset($optimize_options[$option]) && isset($optimize_options[$option]['state'])) {
                $array = $optimize_options[$option];
                $state = $array['state'];
                unset($array['state']);
                $data = $array;

                return ['state' => $state, 'data' => $data];
            }
            return ['state' => "false", 'data' => []];
        } catch (\Exception $e) {
            $GLOBALS['lws_optimize']->lwsop_debug_log("LwsOptimize.php::lwsop_check_option | " . $e);
            return ['state' => "false", 'data' => []];
        }
    }

    /**
     * Add proper JavaScript semicolon handling and statement separation
     * @param string $js_content The JavaScript content to process
     * @return string The processed content with proper statement separation
     */
    private function ensureProperJSTermination($js_content)
    {
        // Remove existing trailing whitespace and semicolons
        $js_content = rtrim($js_content);

        // Check if the content ends with a semicolon, closing brace, or other valid terminator
        $last_char = substr($js_content, -1);
        $valid_terminators = [';', '}', ')', ']'];

        if (!in_array($last_char, $valid_terminators)) {
            // Add semicolon if needed
            $js_content .= ';';
        }

        // Ensure newline for better separation in combined files
        $js_content .= "\n";

        return $js_content;
    }

    /**
     * Compare the given $url of $type (minify/combine) with the exceptions.
     * If there is a match, $url is excluded
     */
    public function check_for_exclusion($url, $type)
    {
        if (empty($type) || empty($url)) {
            return true;
        }

        // If the file is already minified, do not minify it again
        if ($type === 'minify' && preg_match('/(\.min\.js|\.min-[\w\d]+\.js)(\?.*)?$/i', $url)) {
            return true;
        }

        // Never re-process the plugin's own combined/minified output, regardless of
        // any language/domain subdirectory lwsop_get_content_directory() may insert
        if (preg_match('#/cache-js/[^/]+\.min\.js(\?.*)?$#i', $url)) {
            return true;
        }

        // Exclude jQuery and Bootstrap scripts with more specific patterns
        if (preg_match('/(jquery|bootstrap)(-[\d\.]+)?(\.min)?\.js/i', $url)) {
            return true;
        }

        // Always exclude lazy load script to prevent conflicts
        if (strpos($url, 'lws_op_lazyload.js') !== false) {
            return true;
        }

        // Exclude ES6 modules
        if (preg_match('/type\s*=\s*[\'"]module[\'"]/', $url)) {
            return true;
        }

        // Exclude critical WordPress core scripts
        $wp_core_exclusions = [
            'wp-admin', 'wp-includes/js/admin-bar', 'wp-includes/js/customize-',
            'wp-includes/js/media-', 'wp-includes/js/quicktags', 'wp-includes/js/tinymce',
            'wp-includes/js/plupload', 'wp-includes/js/wplink', 'wp-includes/js/heartbeat'
        ];
        foreach ($wp_core_exclusions as $core_script) {
            if (strpos($url, $core_script) !== false) {
                return true;
            }
        }


        // Exclude common problematic scripts (payment, analytics, ads, captcha, chat, CDN, etc.)
        $default_exclusions = [
            'recaptcha', 'grecaptcha', 'stripe', 'paypal', 'mollie', 'klarna', 'checkout',
            'analytics', 'gtag', 'tagmanager', 'facebook', 'fbq', 'pixel', 'adsbygoogle',
            'googletag', 'adservice', 'amazon-adsystem', 'doubleclick', 'googlesyndication',
            'cloudflare', 'jsdelivr', 'cdn.jsdelivr.net', 'cdnjs.cloudflare.com',
            'addthis', 'sharethis', 'disqus', 'hotjar', 'optimizely', 'cookieconsent', 'cookiebot',
            'livechat', 'tawk', 'zendesk', 'intercom', 'chatwoot', 'smartsupp', 'hubspot',
            'matomo', 'piwik', 'yandex', 'mixpanel', 'segment', 'sentry', 'plausible',
            'onesignal', 'pushwoosh', 'pushcrew', 'pushengage',
        ];

        foreach ($default_exclusions as $pattern) {
            if (stripos($url, $pattern) !== false) {
                return true;
            }
        }

        $httpHost = str_replace("www.", "", isset($_SERVER["HTTP_HOST"]) ? sanitize_text_field(wp_unslash($_SERVER["HTTP_HOST"])) : '');

        //<script src="https://server1.opentracker.net/?site=www.site.com"></script>
        if (preg_match("/" . preg_quote($httpHost, "/") . "/i", $url)) {
            if (preg_match("/[\?\=].*" . preg_quote($httpHost, "/") . "/i", $url)) {
                return true;
            }
        } else {
            return true;
        }

        // jQuery is already excluded by name pattern above; reading the file over HTTP on every
        // uncached page load (up to N requests per page) is too costly and unreliable.
        // Removed the synchronous file_get_contents($url) check.

        // If the URL is found in document.write(), ignore it
        preg_match_all("/(document.write\(\s*[^\)]*+\))/xs", $this->content, $matches);
        $writes = $matches[0] ? $matches[0] : [];
        $quoted_url = preg_quote($url, '~');
        foreach ($writes as $write) {
            if (preg_match("~$quoted_url~xs", $write)) {
                return true;
            }
        }

        // If the URL is found in a comment (including IE conditional comments), ignore it
        preg_match_all("/<!--(?:\[if[^\]]*\]>)?.*?(?:<!\[endif\])?-->/s", $this->content, $matches);
        $comments = $matches[0] ? $matches[0] : [];
        foreach ($comments as $comment) {
            if (preg_match("~$quoted_url~is", $comment)) {
                return true;
            }
        }

        // Check for scripts inside conditional comments
        preg_match_all("/<!--\s*\[if[^\]]*\]>.*?<!\[endif\]-->/s", $this->content, $ie_matches);
        if (!empty($ie_matches[0])) {
            foreach ($ie_matches[0] as $conditional_block) {
                if (preg_match("~" . preg_quote($url, "~") . "~is", $conditional_block)) {
                    return true;
                }
            }
        }

        // Additional check: if the script is immediately inside an IE conditional comment
        $pos = strpos($this->content, $url);
        if ($pos !== false) {
            $surrounding = substr($this->content, max(0, $pos - 500), 1000);
            if (preg_match("/<!--\s*\[if[^\]]*\]>.*?" . preg_quote($url, '/') . ".*?<!\[endif\]-->/s", $surrounding)) {
                return true;
            }
        }

        if ($type == "minify") {
            $options_minify = $this->lwsop_check_option('minify_js');
            if ($options_minify['state'] == "true" && isset($options_minify['data']['exclusions'])) {
                $minify_js_exclusions = $options_minify['data']['exclusions'];
            } else {
                $minify_js_exclusions = [];
            }

            foreach ($minify_js_exclusions as $exclusion) {
                $pattern = preg_replace('/(?<!\\\)\*/', '.*', $exclusion);
                $regex_pattern = "#^" . str_replace('\.\*', '.*', preg_quote($pattern, '#')) . "$#";

                if (preg_match("$regex_pattern", $url)) {
                    return true;
                }
            }

            $content = @file_get_contents($url);
            if ($content !== false) {
                if (
                    strpos($content, 'createElementNS') !== false ||
                    strpos($content, 'setAttributeNS') !== false ||
                    strpos($content, 'getAttributeNS') !== false
                ) {
                    return true;
                }




            }
        } elseif ($type == "combine") {
            $options_combine = $this->lwsop_check_option('combine_js');
            if ($options_combine['state'] == "true" && isset($options_combine['data']['exclusions'])) {
                $combine_js_exclusions = $options_combine['data']['exclusions'];
            } else {
                $combine_js_exclusions = [];
            }

            // If the URL was excluded by the user
            foreach ($combine_js_exclusions as $exclusion) {
                $pattern = preg_replace('/(?<!\\\)\*/', '.*', $exclusion);
                $regex_pattern = "#^" . str_replace('\.\*', '.*', preg_quote($pattern, '#')) . "$#";

                if (preg_match("$regex_pattern", $url)) {
                    return true;
                }
            }

            // If the URL is found in a comment, ignore it as there is no point in processing unused files
            preg_match_all("/(<!--\s*.*?-->)/xs", $this->content, $matches);
            $comments = $matches[0] ? $matches[0] : [];
            foreach ($comments as $comment) {
                if (preg_match("~" . preg_quote($url, '~') . "~xs", $comment)) {
                    return true;
                }
            }
        } elseif ($type == "defer") {
            $options_defer = $this->lwsop_check_option('defer_js');
            if ($options_defer['state'] == "true" && isset($options_defer['data']['exclusions'])) {
                $defer_js_exclusions = $options_defer['data']['exclusions'];
            } else {
                $defer_js_exclusions = [];
            }

            foreach ($defer_js_exclusions as $exclusion) {
                if ($exclusion !== '' && strpos($url, $exclusion) !== false) {
                    return true;
                }
                $pattern = preg_replace('/(?<!\\\)\*/', '.*', $exclusion);
                $regex_pattern = "#^" . str_replace('\.\*', '.*', preg_quote($pattern, '#')) . "$#";

                if (preg_match("$regex_pattern", $url)) {
                    return true;
                }
            }
        } elseif ($type == "delay") {
            $options_delay = $this->lwsop_check_option('delay_js');
            if ($options_delay['state'] == "true" && isset($options_delay['data']['exclusions'])) {
                $delay_js_exclusions = $options_delay['data']['exclusions'];
            } else {
                $delay_js_exclusions = [];
            }

            foreach ($delay_js_exclusions as $exclusion) {
                if ($exclusion !== '' && strpos($url, $exclusion) !== false) {
                    return true;
                }
                $pattern = preg_replace('/(?<!\\\)\*/', '.*', $exclusion);
                $regex_pattern = "#^" . str_replace('\.\*', '.*', preg_quote($pattern, '#')) . "$#";

                if (preg_match("$regex_pattern", $url)) {
                    return true;
                }
            }
        } else {
            $options_combine = get_option('lws_optimize_config_array', []);
            if (isset($options_combine['minify_html']['state']) && $options_combine['minify_html']['state'] == "true" && isset($options_combine['minify_html']['exclusions'])) {
                $combine_html_exclusions = $options_combine['minify_html']['exclusions'];
                foreach ($combine_html_exclusions as $exclusion) {
                    $pattern = preg_replace('/(?<!\\\)\*/', '.*', $exclusion);
                    $regex_pattern = "#^" . str_replace('\.\*', '.*', preg_quote($pattern, '#')) . "$#";

                    if (preg_match("$regex_pattern", $url)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }
    // phpcs:enable WordPress.WP.EnqueuedResources.NonEnqueuedScript,WordPress.WP.AlternativeFunctions.file_system_operations_mkdir,WordPress.WP.AlternativeFunctions.file_system_operations_touch
}

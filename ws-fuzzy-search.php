<?php
/**
 * Plugin Name: WS Fuzzy Search
 * Description: Typo-tolerante WooCommerce productzoek tegen het eigen catalogus-vocabulaire. "Hary Poter" -> "Harry Potter". Corrigeert nooit naar woorden buiten de eigen catalogus en routeert herkende thema's en categorieen naar een exacte tax_query. Instelbaar via WooCommerce -> Fuzzy Search.
 * Version: 1.0.0
 * Author: Webshopschool
 * Requires Plugins: woocommerce
 * Text Domain: ws-fuzzy-search
 */

if (!defined('ABSPATH')) exit;

define('WS_FZ_VERSION', '1.0.0');
define('WS_FZ_OPTION', 'ws_fz_settings');
define('WS_FZ_TRANSIENT', 'ws_fz_vocab');

// GitHub repo used by the self-updater (owner/repo). Override via wp-config if needed.
if (!defined('WS_FZ_GITHUB_REPO')) {
    define('WS_FZ_GITHUB_REPO', 'Ecomscene/ws-fuzzy-search');
}

/* ============================================================
 *  GitHub self-updater (checks releases/latest, 12h cache)
 * ============================================================ */

require_once __DIR__ . '/includes/class-ws-fz-updater.php';

if (is_admin()) {
    new WS_FZ_Updater(__FILE__, WS_FZ_GITHUB_REPO, WS_FZ_VERSION);
}

/* ============================================================
 *  Settings
 * ============================================================ */

if (!function_exists('ws_fz_defaults')) {
    function ws_fz_defaults() {
        return [
            'enabled'      => 1,
            'theme_parent' => 0,   // term_id van de "thema"-container; 0 = geen thema-routing
            'exclude'      => [],  // term_ids die geen losse zoekwoorden mogen leveren
            'min_results'  => 3,   // generieke correctie alleen als origineel < dit aantal titels matcht
            'stopwords'    => 'gr, ml, cm, mm, de, het, een, en, van, voor, met, set, los, per, the, and, xl, mini',
        ];
    }
}

if (!function_exists('ws_fz_settings')) {
    function ws_fz_settings() {
        $s = get_option(WS_FZ_OPTION, []);
        if (!is_array($s)) $s = [];
        $s = array_merge(ws_fz_defaults(), $s);
        $s['enabled']      = !empty($s['enabled']) ? 1 : 0;
        $s['theme_parent'] = (int) $s['theme_parent'];
        $s['exclude']      = array_values(array_unique(array_map('intval', (array) $s['exclude'])));
        $s['min_results']  = max(0, (int) $s['min_results']);
        return $s;
    }
}

if (!function_exists('ws_fz_stopwords')) {
    function ws_fz_stopwords() {
        $s = ws_fz_settings();
        $parts = preg_split('/[\s,]+/', ws_fz_norm($s['stopwords']));
        return array_flip(array_filter((array) $parts));
    }
}

/* ============================================================
 *  Helpers
 * ============================================================ */

if (!function_exists('ws_fz_norm')) {
    function ws_fz_norm($s) {
        $s = remove_accents((string) $s);
        $s = strtolower($s);
        $s = preg_replace('/[^a-z0-9]+/', ' ', $s);
        return trim(preg_replace('/\s+/', ' ', $s));
    }
}

if (!function_exists('ws_fz_flush')) {
    function ws_fz_flush() {
        delete_transient(WS_FZ_TRANSIENT);
    }
}

/* ============================================================
 *  Vocabulaire-opbouw (gecached als transient, 1 dag)
 * ============================================================ */

if (!function_exists('ws_fz_vocab')) {
    function ws_fz_vocab() {
        $v = get_transient(WS_FZ_TRANSIENT);
        if (is_array($v) && isset($v['words'])) return $v;

        $s            = ws_fz_settings();
        $theme_parent = (int) $s['theme_parent'];     // 0 = geen thema-routing
        $excl         = $s['exclude'];
        if ($theme_parent) $excl[] = $theme_parent;    // container zelf nooit als los woord
        $excl = array_values(array_unique($excl));
        $stop = ws_fz_stopwords();

        $words = [];
        $prio  = [];
        $theme_map = [];
        $cat_map = [];

        foreach ((array) get_terms(['taxonomy' => 'product_cat', 'hide_empty' => false]) as $t) {
            if (!is_object($t)) continue;
            $n  = ws_fz_norm($t->name);
            $sl = ws_fz_norm($t->slug);
            $isThemeChild = $theme_parent && ((int) $t->parent === $theme_parent);
            $isTopCat     = ((int) $t->parent === 0) && !in_array((int) $t->term_id, $excl, true);
            $isTC = $isThemeChild || $isTopCat;

            if ($isThemeChild) {
                if ($n !== '')  $theme_map[$n]  = (int) $t->term_id;
                if ($sl !== '') $theme_map[$sl] = (int) $t->term_id;
            } elseif ($isTopCat) {
                if ($n !== '')  $cat_map[$n]  = (int) $t->term_id;
                if ($sl !== '') $cat_map[$sl] = (int) $t->term_id;
            }
            if (in_array((int) $t->term_id, $excl, true)) continue; // geen losse woorden uit container-cats
            foreach (explode(' ', $n) as $w) {
                if (strlen($w) >= 3) { $words[$w] = 1; if ($isTC) $prio[$w] = 1; }
            }
        }

        foreach ((array) get_terms(['taxonomy' => 'product_tag', 'hide_empty' => false]) as $t) {
            if (!is_object($t)) continue;
            foreach (explode(' ', ws_fz_norm($t->name)) as $w) if (strlen($w) >= 3) $words[$w] = 1;
        }

        global $wpdb;
        $titles = $wpdb->get_col("SELECT post_title FROM {$wpdb->posts} WHERE post_type='product' AND post_status='publish'");
        foreach ((array) $titles as $ti) {
            foreach (explode(' ', ws_fz_norm($ti)) as $w) {
                if (strlen($w) >= 3 && !isset($stop[$w]) && !ctype_digit($w)) $words[$w] = 1;
            }
        }

        $v = ['words' => array_keys($words), 'prio' => $prio, 'theme_map' => $theme_map, 'cat_map' => $cat_map];
        set_transient(WS_FZ_TRANSIENT, $v, DAY_IN_SECONDS);
        return $v;
    }
}

if (!function_exists('ws_fz_correct')) {
    function ws_fz_correct($tok, $words, $prio) {
        $len = strlen($tok);
        if ($len < 4) return $tok;
        $thr = $len <= 5 ? 1 : ($len <= 8 ? 2 : 3);
        $best = PHP_INT_MAX; $priCount = 0; $nonCount = 0; $priWord = null; $nonWord = null;
        foreach ($words as $w) {
            $dl = strlen($w) - $len; if ($dl < 0) $dl = -$dl;
            if ($dl > $thr) continue;
            $d = levenshtein($tok, $w);
            if ($d < $best) {
                $best = $d; $priCount = 0; $nonCount = 0; $priWord = null; $nonWord = null;
                if (isset($prio[$w])) { $priCount = 1; $priWord = $w; } else { $nonCount = 1; $nonWord = $w; }
            } elseif ($d === $best) {
                if (isset($prio[$w])) { $priCount++; $priWord = $w; } else { $nonCount++; $nonWord = $w; }
            }
        }
        if ($best === 0)  return $tok;             // al een geldig catalogus-woord
        if ($best > $thr) return $tok;
        if ($priCount === 1) return $priWord;                       // unieke thema/cat match wint
        if ($priCount === 0 && $nonCount === 1) return $nonWord;    // unieke gewone match
        return $tok;                                                // ambigu -> niet corrigeren
    }
}

if (!function_exists('ws_fz_count_titles')) {
    function ws_fz_count_titles($tokens) {
        if (!$tokens) return 0;
        global $wpdb;
        $cond = [];
        foreach ($tokens as $t) {
            $cond[] = $wpdb->prepare('post_title LIKE %s', '%' . $wpdb->esc_like($t) . '%');
        }
        return (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type='product' AND post_status='publish' AND " . implode(' AND ', $cond)
        );
    }
}

/* ============================================================
 *  Zoek-routering
 * ============================================================ */

add_action('pre_get_posts', function ($query) {
    $s = ws_fz_settings();
    if (!$s['enabled']) return;
    if (is_admin() || !$query->is_main_query() || !$query->is_search()) return;
    $pt = $query->get('post_type');
    $is_product = ($pt === 'product') || (is_array($pt) && in_array('product', $pt, true));
    if (!$is_product) return;

    $raw = trim((string) $query->get('s'));
    if ($raw === '') return;

    $rawTokens = array_values(array_filter(explode(' ', ws_fz_norm($raw)), function ($w) { return strlen($w) >= 2; }));
    if (!$rawTokens) return;

    $vocab = ws_fz_vocab();
    $words = $vocab['words'];
    $prio  = $vocab['prio'];
    $ctok = array_map(function ($t) use ($words, $prio) { return ws_fz_correct($t, $words, $prio); }, $rawTokens);

    // 1) Thema-detectie: langste n-gram (3..1 woorden) dat matcht met een thema-child
    $theme_id = 0; $consumed = [];
    $n = count($ctok);
    for ($size = min(3, $n); $size >= 1 && !$theme_id; $size--) {
        for ($i = 0; $i + $size <= $n; $i++) {
            $phrase = implode(' ', array_slice($ctok, $i, $size));
            if (isset($vocab['theme_map'][$phrase])) {
                $theme_id = $vocab['theme_map'][$phrase];
                for ($k = $i; $k < $i + $size; $k++) $consumed[$k] = true;
                break;
            }
        }
    }

    if ($theme_id) {
        $remain = [];
        foreach ($ctok as $k => $w) if (empty($consumed[$k])) $remain[] = $w;
        $tq = (array) $query->get('tax_query');
        $tq[] = ['taxonomy' => 'product_cat', 'field' => 'term_id', 'terms' => [$theme_id]];
        $query->set('tax_query', $tq);
        if ($remain) {
            $query->set('s', implode(' ', $remain)); // verder filteren binnen het thema
        } else {
            $query->set('ws_fz_blank', true);          // toon alle producten van dit thema
        }
        return;
    }

    // 2) Volledige product-categorie match -> exacte tax_query
    $catphrase = implode(' ', $ctok);
    if (isset($vocab['cat_map'][$catphrase])) {
        $tq = (array) $query->get('tax_query');
        $tq[] = ['taxonomy' => 'product_cat', 'field' => 'term_id', 'terms' => [$vocab['cat_map'][$catphrase]]];
        $query->set('tax_query', $tq);
        $query->set('ws_fz_blank', true);
        return;
    }

    // 3) Generieke spellingcorrectie — alleen als de originele zoekopdracht weinig oplevert
    $corrected = implode(' ', $ctok);
    if ($corrected !== implode(' ', $rawTokens) && ws_fz_count_titles($rawTokens) < $s['min_results']) {
        $query->set('s', $corrected);
    }
}, 20);

add_filter('posts_search', function ($search, $query) {
    if ($query->get('ws_fz_blank')) return '';
    return $search;
}, 10, 2);

/* ============================================================
 *  Cache leegmaken bij wijzigingen
 * ============================================================ */

add_action('save_post_product',   'ws_fz_flush');
add_action('edited_product_cat',  'ws_fz_flush');
add_action('created_product_cat', 'ws_fz_flush');
add_action('delete_product_cat',  'ws_fz_flush');
add_action('edited_product_tag',  'ws_fz_flush');

/* ============================================================
 *  Admin: WooCommerce -> Fuzzy Search
 * ============================================================ */

add_action('admin_menu', function () {
    add_submenu_page(
        'woocommerce',
        'Fuzzy Search',
        'Fuzzy Search',
        'manage_woocommerce',
        'ws-fuzzy-search',
        'ws_fz_render_settings_page'
    );
});

add_action('admin_init', function () {
    register_setting('ws_fz_group', WS_FZ_OPTION, 'ws_fz_sanitize');
});

if (!function_exists('ws_fz_sanitize')) {
    function ws_fz_sanitize($input) {
        $out = ws_fz_defaults();
        $out['enabled']      = !empty($input['enabled']) ? 1 : 0;
        $out['theme_parent'] = isset($input['theme_parent']) ? (int) $input['theme_parent'] : 0;
        $out['exclude']      = isset($input['exclude']) ? array_values(array_unique(array_map('intval', (array) $input['exclude']))) : [];
        $out['min_results']  = isset($input['min_results']) ? max(0, (int) $input['min_results']) : 3;
        $out['stopwords']    = isset($input['stopwords']) ? sanitize_textarea_field($input['stopwords']) : $out['stopwords'];
        ws_fz_flush(); // instellingen gewijzigd -> vocab opnieuw opbouwen
        return $out;
    }
}

// Aparte knop "Cache herbouwen"
add_action('admin_post_ws_fz_flush', function () {
    if (!current_user_can('manage_woocommerce')) wp_die('Geen toegang.');
    check_admin_referer('ws_fz_flush');
    ws_fz_flush();
    ws_fz_vocab(); // direct opnieuw opbouwen
    wp_safe_redirect(add_query_arg(['page' => 'ws-fuzzy-search', 'flushed' => '1'], admin_url('admin.php')));
    exit;
});

if (!function_exists('ws_fz_render_settings_page')) {
    function ws_fz_render_settings_page() {
        if (!current_user_can('manage_woocommerce')) return;
        $s = ws_fz_settings();

        $top_cats = get_terms([
            'taxonomy'   => 'product_cat',
            'hide_empty' => false,
            'parent'     => 0,
            'orderby'    => 'name',
        ]);
        $all_cats = get_terms([
            'taxonomy'   => 'product_cat',
            'hide_empty' => false,
            'orderby'    => 'name',
        ]);

        $vocab = get_transient(WS_FZ_TRANSIENT);
        $stat_words  = is_array($vocab) && isset($vocab['words'])     ? count($vocab['words'])     : 0;
        $stat_themes = is_array($vocab) && isset($vocab['theme_map']) ? count($vocab['theme_map']) : 0;
        $stat_cats   = is_array($vocab) && isset($vocab['cat_map'])   ? count($vocab['cat_map'])   : 0;
        ?>
        <div class="wrap">
            <h1>Fuzzy Search</h1>
            <p style="max-width:760px">
                Typo-tolerante productzoek tegen het eigen catalogus-vocabulaire.
                Zoekwoorden worden alleen gecorrigeerd naar woorden die echt in deze shop voorkomen
                (categorie- en tagnamen + producttitels). Herkende thema's en categorieen worden
                direct naar de juiste categoriepagina gerouteerd.
            </p>

            <?php if (!empty($_GET['flushed'])) : ?>
                <div class="notice notice-success is-dismissible"><p>Vocabulaire-cache opnieuw opgebouwd.</p></div>
            <?php endif; ?>

            <form method="post" action="options.php">
                <?php settings_fields('ws_fz_group'); ?>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row">Ingeschakeld</th>
                        <td>
                            <label>
                                <input type="checkbox" name="<?php echo esc_attr(WS_FZ_OPTION); ?>[enabled]" value="1" <?php checked($s['enabled'], 1); ?>>
                                Fuzzy search actief op de productzoekopdrachten
                            </label>
                        </td>
                    </tr>

                    <tr>
                        <th scope="row"><label for="ws_fz_theme_parent">Thema-container</label></th>
                        <td>
                            <select id="ws_fz_theme_parent" name="<?php echo esc_attr(WS_FZ_OPTION); ?>[theme_parent]">
                                <option value="0" <?php selected($s['theme_parent'], 0); ?>>— Geen thema-routing —</option>
                                <?php foreach ((array) $top_cats as $c) : if (!is_object($c)) continue; ?>
                                    <option value="<?php echo (int) $c->term_id; ?>" <?php selected($s['theme_parent'], (int) $c->term_id); ?>>
                                        <?php echo esc_html($c->name); ?> (#<?php echo (int) $c->term_id; ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <p class="description">
                                De bovenliggende categorie waarvan de <em>onderliggende</em> categorieen als thema's
                                gelden (bijv. "Per thema"). Zoeken op een thema toont meteen alle producten daarvan.
                                Laat op "Geen" staan als de shop geen thema-structuur heeft.
                            </p>
                        </td>
                    </tr>

                    <tr>
                        <th scope="row"><label for="ws_fz_exclude">Uitgesloten categorieen</label></th>
                        <td>
                            <select id="ws_fz_exclude" name="<?php echo esc_attr(WS_FZ_OPTION); ?>[exclude][]" multiple size="10" style="min-width:340px">
                                <?php foreach ((array) $all_cats as $c) : if (!is_object($c)) continue; ?>
                                    <option value="<?php echo (int) $c->term_id; ?>" <?php echo in_array((int) $c->term_id, $s['exclude'], true) ? 'selected' : ''; ?>>
                                        <?php echo esc_html($c->name); ?> (#<?php echo (int) $c->term_id; ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <p class="description">
                                Container-/verzamelcategorieen (bijv. "Bestsellers", "Gelegenheid", "Geen categorie")
                                die geen losse zoekwoorden mogen leveren. Houd Ctrl/Cmd ingedrukt voor meerdere.
                            </p>
                        </td>
                    </tr>

                    <tr>
                        <th scope="row"><label for="ws_fz_min_results">Drempel generieke correctie</label></th>
                        <td>
                            <input type="number" min="0" step="1" id="ws_fz_min_results"
                                   name="<?php echo esc_attr(WS_FZ_OPTION); ?>[min_results]"
                                   value="<?php echo (int) $s['min_results']; ?>" class="small-text">
                            <p class="description">
                                Algemene spellingcorrectie wordt alleen toegepast als de oorspronkelijke zoekopdracht
                                <strong>minder dan dit aantal</strong> producttitels oplevert. Standaard 3.
                            </p>
                        </td>
                    </tr>

                    <tr>
                        <th scope="row"><label for="ws_fz_stopwords">Stopwoorden</label></th>
                        <td>
                            <textarea id="ws_fz_stopwords" name="<?php echo esc_attr(WS_FZ_OPTION); ?>[stopwords]"
                                      rows="3" class="large-text code"><?php echo esc_textarea($s['stopwords']); ?></textarea>
                            <p class="description">
                                Woorden uit producttitels die niet als zoekvocabulaire meetellen
                                (eenheden, lidwoorden, etc.). Komma- of spatie-gescheiden.
                            </p>
                        </td>
                    </tr>
                </table>

                <?php submit_button('Instellingen opslaan'); ?>
            </form>

            <hr>
            <h2>Vocabulaire-cache</h2>
            <p>
                Woorden: <strong><?php echo (int) $stat_words; ?></strong> &nbsp;·&nbsp;
                Thema's: <strong><?php echo (int) $stat_themes; ?></strong> &nbsp;·&nbsp;
                Categorieen: <strong><?php echo (int) $stat_cats; ?></strong>
                <?php if (!$stat_words) echo '<em>(nog niet opgebouwd — wordt automatisch aangemaakt bij de eerste zoekopdracht)</em>'; ?>
            </p>
            <p class="description">De cache wordt automatisch ververst bij product- of categoriewijzigingen en bij het opslaan van deze instellingen.</p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="ws_fz_flush">
                <?php wp_nonce_field('ws_fz_flush'); ?>
                <?php submit_button('Cache nu herbouwen', 'secondary', 'submit', false); ?>
            </form>
        </div>
        <?php
    }
}

register_deactivation_hook(__FILE__, 'ws_fz_flush');

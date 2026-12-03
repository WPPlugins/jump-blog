<?php
/**
 * Plugin Name:       Jump Blog
 * Plugin URI:        https://jumpblog.com.br
 * Description:       Connect WordPress to the Jump Blog service: SEO articles written and published automatically on your blog.
 * Version:           1.3.1
 * Requires at least: 5.3
 * Requires PHP:      7.4
 * Author:            Jump Blog
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       jump-blog
 */

if (!defined('ABSPATH')) {
    exit;
}

define('JUMPBLOG_VERSION', '1.3.1');
define('JUMPBLOG_SERVICE', 'https://jumpblog.com.br/');
define('JUMPBLOG_ROLE', 'jumpblog_publisher');

/* ------------------------------------------------------------------ activation */

register_activation_hook(__FILE__, 'jumpblog_activate');
/**
 * Activation only creates the private connection key (a plugin option).
 * It does not create users, change pages, menus or reading settings, and does not contact any server.
 * The limited "Jump Blog" user is created when the administrator opens Settings > Jump Blog.
 */
function jumpblog_activate()
{
    if (!get_option('jumpblog_key')) {
        update_option('jumpblog_key', jumpblog_new_key(), false);
    }
}

/* ------------------------------------------------------------------ limited user used by the connection */

/**
 * Capabilities of the "Jump Blog" role: content work only.
 * No unfiltered_html (post content is filtered by wp_kses), no delete, no users, plugins, themes, options or files.
 */
function jumpblog_caps()
{
    return array(
        'read'                    => true,
        'upload_files'            => true,
        'edit_posts'              => true,
        'edit_others_posts'       => true,
        'edit_published_posts'    => true,
        'publish_posts'           => true,
        // Create a post category when no existing one fits the article (deleting or editing categories is not allowed by the route list).
        'manage_categories'       => true,
        // WooCommerce products, used only by the optional Jump SEO feature.
        'edit_products'           => true,
        'edit_others_products'    => true,
        'edit_published_products' => true,
        'edit_private_products'   => true,
        'read_private_products'   => true,
    );
}

function jumpblog_ensure_role()
{
    $role = get_role(JUMPBLOG_ROLE);
    if (!$role) {
        add_role(JUMPBLOG_ROLE, 'Jump Blog (content only)', jumpblog_caps());

        return;
    }
    $wanted = jumpblog_caps();
    foreach (array_keys($role->capabilities) as $cap) {
        if (!isset($wanted[$cap])) {
            $role->remove_cap($cap);
        }
    }
    foreach ($wanted as $cap => $grant) {
        $role->add_cap($cap, $grant);
    }
}

/** Fingerprint of the role capabilities: when the list changes in an update, the role is repaired. */
function jumpblog_caps_hash()
{
    return md5((string) wp_json_encode(jumpblog_caps()));
}

/** Returns the ID of the "Jump Blog" user if it exists and has only the limited role, otherwise 0. */
function jumpblog_bot_id()
{
    $uid  = (int) get_option('jumpblog_bot');
    $user = $uid ? get_userdata($uid) : false;
    if (!$user || array_values((array) $user->roles) !== array(JUMPBLOG_ROLE) || user_can($user, 'manage_options')) {
        return 0;
    }

    return $uid;
}

/** Creates (or repairs) the limited "Jump Blog" user. Runs only for an administrator in wp-admin. */
function jumpblog_ensure_user()
{
    jumpblog_ensure_role();
    update_option('jumpblog_caps', jumpblog_caps_hash(), false);
    $uid  = (int) get_option('jumpblog_bot');
    $user = $uid ? get_userdata($uid) : false;
    if ($user) {
        if (array_values((array) $user->roles) !== array(JUMPBLOG_ROLE)) {
            $user->set_role(JUMPBLOG_ROLE);
        }

        return $uid;
    }
    $login = 'jumpblog';
    $n     = 1;
    while (username_exists($login)) {
        $n++;
        $login = 'jumpblog' . $n;
    }
    $uid = wp_insert_user(array(
        'user_login'   => $login,
        'user_pass'    => wp_generate_password(48, true, true),
        'display_name' => 'Jump Blog',
        'nickname'     => 'Jump Blog',
        'role'         => JUMPBLOG_ROLE,
    ));
    if (is_wp_error($uid)) {
        return 0;
    }
    update_option('jumpblog_bot', (int) $uid, false);
    delete_option('jumpblog_user');

    return (int) $uid;
}

// The "Jump Blog" user cannot log in and cannot have application passwords.
add_filter('authenticate', function ($user) {
    if ($user instanceof WP_User && (int) $user->ID === (int) get_option('jumpblog_bot')) {
        return new WP_Error('jumpblog_no_login', __('This user is used only by the Jump Blog connection and cannot log in.', 'jump-blog'));
    }

    return $user;
}, 100);

add_filter('wp_is_application_passwords_available_for_user', function ($available, $user) {
    return ($user instanceof WP_User && (int) $user->ID === (int) get_option('jumpblog_bot')) ? false : $available;
}, 10, 2);

/**
 * New posts created by the Jump Blog connection are signed by the site administrator, not by the
 * technical "Jump Blog" user, unless the request names an author. Only the author shown changes:
 * the request still runs with the limited role.
 */
add_filter('rest_pre_insert_post', function ($prepared, $request) {
    if (!empty($prepared->ID) || isset($request['author']) || !jumpblog_bot_id() || get_current_user_id() !== jumpblog_bot_id()) {
        return $prepared;
    }
    $admins = get_users(array('role' => 'administrator', 'number' => 1, 'fields' => 'ID', 'orderby' => 'ID'));
    if ($admins) {
        $prepared->post_author = (int) $admins[0];
    }

    return $prepared;
}, 10, 2);

/* ------------------------------------------------------------------ Blog page and menu link */

/**
 * Runs only when the site administrator clicks the button in Settings > Jump Blog:
 * - if the site has no posts page, it creates a new "Blog" page and sets it as the posts page;
 * - an existing page is used only if it is the current posts page, or if it is an empty "blog" page that is not the front page;
 * - it adds "Blog" to the main menu, if the theme uses classic menus and the link is not there yet.
 * Nothing is changed when the home page already shows the posts.
 */
function jumpblog_setup_blog()
{
    $res  = array('page' => 0, 'menu' => '', 'note' => '');
    $page = 0;
    if (get_option('show_on_front') !== 'page') {
        $res['note'] = 'home';
    } else {
        $pfp   = (int) get_option('page_for_posts');
        $front = (int) get_option('page_on_front');
        if ($pfp && get_post_status($pfp) === 'publish') {
            $page = $pfp;
        } else {
            $existing = get_page_by_path('blog');
            if ($existing) {
                $empty = trim(wp_strip_all_tags((string) $existing->post_content)) === '';
                if ($existing->post_status === 'publish' && $empty && (int) $existing->ID !== $front) {
                    $page = (int) $existing->ID;
                } else {
                    // A "blog" page with its own content already exists: leave it alone.
                    $res['note'] = 'exists';
                }
            } else {
                $page = (int) wp_insert_post(array(
                    'post_type'   => 'page',
                    'post_status' => 'publish',
                    'post_title'  => 'Blog',
                    'post_name'   => 'blog',
                ));
            }
            if ($page && $page !== $front) {
                update_option('page_for_posts', $page);
            }
        }
    }
    $res['page'] = $page;

    if ($page && !(function_exists('wp_is_block_theme') && wp_is_block_theme())) {
        $locations = get_nav_menu_locations();
        $menu_id   = 0;
        foreach (array('primary', 'menu-1', 'main', 'main-menu', 'header', 'header-menu', 'top') as $loc) {
            if (!empty($locations[$loc])) {
                $menu_id = (int) $locations[$loc];
                break;
            }
        }
        if (!$menu_id) {
            foreach ($locations as $id) {
                if ($id) {
                    $menu_id = (int) $id;
                    break;
                }
            }
        }
        if ($menu_id) {
            $already = false;
            foreach ((array) wp_get_nav_menu_items($menu_id) as $item) {
                if ((int) $item->object_id === $page && $item->object === 'page') {
                    $already = true;
                    break;
                }
            }
            if (!$already) {
                wp_update_nav_menu_item($menu_id, 0, array(
                    'menu-item-title'     => 'Blog',
                    'menu-item-object'    => 'page',
                    'menu-item-object-id' => $page,
                    'menu-item-type'      => 'post_type',
                    'menu-item-status'    => 'publish',
                ));
            }
            $res['menu'] = 'ok';
        } else {
            $res['menu'] = 'nomenu';
        }
    } elseif ($page) {
        $res['menu'] = 'block';
    }
    update_option('jumpblog_setup', $res, false);

    return $res;
}

function jumpblog_new_key()
{
    return 'jbk_' . bin2hex(random_bytes(20));
}

/* ------------------------------------------------------------------ testi */

function jumpblog_t($k)
{
    $s = array(
        'en' => array(
            'title'   => 'Jump Blog',
            'intro'   => 'Jump Blog writes and publishes SEO articles on this site automatically.',
            'step1'   => 'Copy your key:',
            'step2'   => 'In Jump Blog open <b>Connect site &gt; WordPress</b>, enter the address of this site and paste the key.',
            'copy'    => 'Copy',
            'copied'  => 'Copied',
            'site'    => 'Address of this site:',
            'status'  => 'Status:',
            'on'      => 'Connected — last contact: %s',
            'off'     => 'Not connected yet',
            'regen'   => 'Create a new key',
            'regen_q' => 'The old key will stop working. Continue?',
            'done'    => 'New key created: paste it in Jump Blog.',
            'notice'  => 'Jump Blog is active. <a href="%s">Copy your key</a> to connect the site.',
            'set'     => 'Settings',
            'open'    => 'Open Jump Blog',
            'blog'    => 'Blog page:',
            'bloghome'=> 'Articles are shown on the home page of the site.',
            'menuok'  => 'Blog link in the main menu: OK',
            'menublk' => 'Your theme uses the Site Editor: add the Blog page to the menu from Appearance > Editor.',
            'menuno'  => 'No main menu found: add the Blog page to your menu from Appearance > Menus.',
            'redo'    => 'Check blog page and menu again',
            'setup_q' => 'Jump Blog can create a "Blog" page for the articles and add it to your main menu. Nothing is changed until you click the button.',
            'setup'   => 'Create the Blog page and menu link',
            'exists'  => 'A "blog" page with its own content already exists and was not changed: choose your posts page in Settings > Reading.',
            'bot'     => 'Connection user: "Jump Blog", content only (posts, images and, for Jump SEO, products). It cannot log in or manage plugins, themes, users or settings.',
            'nobot'   => 'The Jump Blog user could not be created. Reload this page to try again.',
        ),
        'it' => array(
            'title'   => 'Jump Blog',
            'intro'   => 'Jump Blog scrive e pubblica in automatico articoli SEO su questo sito.',
            'step1'   => 'Copia la tua chiave:',
            'step2'   => 'In Jump Blog apri <b>Collega il sito &gt; WordPress</b>, scrivi l\'indirizzo di questo sito e incolla la chiave.',
            'copy'    => 'Copia',
            'copied'  => 'Copiata',
            'site'    => 'Indirizzo di questo sito:',
            'status'  => 'Stato:',
            'on'      => 'Collegato — ultimo contatto: %s',
            'off'     => 'Non ancora collegato',
            'regen'   => 'Crea una nuova chiave',
            'regen_q' => 'La chiave vecchia smetterà di funzionare. Continuare?',
            'done'    => 'Nuova chiave creata: incollala in Jump Blog.',
            'notice'  => 'Jump Blog è attivo. <a href="%s">Copia la tua chiave</a> per collegare il sito.',
            'set'     => 'Impostazioni',
            'open'    => 'Apri Jump Blog',
            'blog'    => 'Pagina Blog:',
            'bloghome'=> 'Gli articoli sono mostrati nella home page del sito.',
            'menuok'  => 'Link Blog nel menu principale: OK',
            'menublk' => 'Il tuo tema usa l\'Editor del sito: aggiungi la pagina Blog al menu da Aspetto > Editor.',
            'menuno'  => 'Nessun menu principale trovato: aggiungi la pagina Blog al menu da Aspetto > Menu.',
            'redo'    => 'Ricontrolla pagina Blog e menu',
            'setup_q' => 'Jump Blog può creare una pagina "Blog" per gli articoli e aggiungerla al menu principale. Non cambia niente finché non clicchi il pulsante.',
            'setup'   => 'Crea la pagina Blog e il link nel menu',
            'exists'  => 'Esiste già una pagina "blog" con dei contenuti e non è stata toccata: scegli la pagina degli articoli in Impostazioni > Lettura.',
            'bot'     => 'Utente del collegamento: "Jump Blog", solo contenuti (articoli, immagini e, per Jump SEO, prodotti). Non può accedere né gestire plugin, temi, utenti o impostazioni.',
            'nobot'   => 'Non è stato possibile creare l\'utente Jump Blog. Ricarica questa pagina per riprovare.',
        ),
        'pt' => array(
            'title'   => 'Jump Blog',
            'intro'   => 'O Jump Blog escreve e publica artigos SEO neste site automaticamente.',
            'step1'   => 'Copie a sua chave:',
            'step2'   => 'No Jump Blog abra <b>Conectar site &gt; WordPress</b>, digite o endereço deste site e cole a chave.',
            'copy'    => 'Copiar',
            'copied'  => 'Copiada',
            'site'    => 'Endereço deste site:',
            'status'  => 'Status:',
            'on'      => 'Conectado — último contato: %s',
            'off'     => 'Ainda não conectado',
            'regen'   => 'Criar uma nova chave',
            'regen_q' => 'A chave antiga deixará de funcionar. Continuar?',
            'done'    => 'Nova chave criada: cole-a no Jump Blog.',
            'notice'  => 'O Jump Blog está ativo. <a href="%s">Copie a sua chave</a> para conectar o site.',
            'set'     => 'Configurações',
            'open'    => 'Abrir o Jump Blog',
            'blog'    => 'Página do Blog:',
            'bloghome'=> 'Os artigos aparecem na página inicial do site.',
            'menuok'  => 'Link do Blog no menu principal: OK',
            'menublk' => 'Seu tema usa o Editor do site: adicione a página Blog ao menu em Aparência > Editor.',
            'menuno'  => 'Nenhum menu principal encontrado: adicione a página Blog ao menu em Aparência > Menus.',
            'redo'    => 'Verificar novamente a página Blog e o menu',
            'setup_q' => 'O Jump Blog pode criar uma página "Blog" para os artigos e adicioná-la ao menu principal. Nada é alterado até você clicar no botão.',
            'setup'   => 'Criar a página Blog e o link no menu',
            'exists'  => 'Já existe uma página "blog" com conteúdo próprio e ela não foi alterada: escolha a página de posts em Configurações > Leitura.',
            'bot'     => 'Usuário da conexão: "Jump Blog", somente conteúdo (posts, imagens e, no Jump SEO, produtos). Não pode fazer login nem gerenciar plugins, temas, usuários ou configurações.',
            'nobot'   => 'Não foi possível criar o usuário Jump Blog. Recarregue esta página para tentar novamente.',
        ),
        'es' => array(
            'title'   => 'Jump Blog',
            'intro'   => 'Jump Blog escribe y publica artículos SEO en este sitio automáticamente.',
            'step1'   => 'Copia tu clave:',
            'step2'   => 'En Jump Blog abre <b>Conectar sitio &gt; WordPress</b>, escribe la dirección de este sitio y pega la clave.',
            'copy'    => 'Copiar',
            'copied'  => 'Copiada',
            'site'    => 'Dirección de este sitio:',
            'status'  => 'Estado:',
            'on'      => 'Conectado — último contacto: %s',
            'off'     => 'Todavía no conectado',
            'regen'   => 'Crear una clave nueva',
            'regen_q' => 'La clave anterior dejará de funcionar. ¿Continuar?',
            'done'    => 'Clave nueva creada: pégala en Jump Blog.',
            'notice'  => 'Jump Blog está activo. <a href="%s">Copia tu clave</a> para conectar el sitio.',
            'set'     => 'Ajustes',
            'open'    => 'Abrir Jump Blog',
            'blog'    => 'Página del Blog:',
            'bloghome'=> 'Los artículos se muestran en la página de inicio del sitio.',
            'menuok'  => 'Enlace del Blog en el menú principal: OK',
            'menublk' => 'Tu tema usa el Editor del sitio: añade la página Blog al menú desde Apariencia > Editor.',
            'menuno'  => 'No se encontró un menú principal: añade la página Blog al menú desde Apariencia > Menús.',
            'redo'    => 'Comprobar de nuevo la página Blog y el menú',
            'setup_q' => 'Jump Blog puede crear una página "Blog" para los artículos y añadirla al menú principal. No se cambia nada hasta que pulses el botón.',
            'setup'   => 'Crear la página Blog y el enlace en el menú',
            'exists'  => 'Ya existe una página "blog" con contenido propio y no se ha modificado: elige la página de entradas en Ajustes > Lectura.',
            'bot'     => 'Usuario de la conexión: "Jump Blog", solo contenido (entradas, imágenes y, para Jump SEO, productos). No puede iniciar sesión ni gestionar plugins, temas, usuarios o ajustes.',
            'nobot'   => 'No se pudo crear el usuario Jump Blog. Recarga esta página para intentarlo de nuevo.',
        ),
        'fr' => array(
            'title'   => 'Jump Blog',
            'intro'   => 'Jump Blog rédige et publie automatiquement des articles SEO sur ce site.',
            'step1'   => 'Copiez votre clé :',
            'step2'   => 'Dans Jump Blog ouvrez <b>Connecter le site &gt; WordPress</b>, saisissez l\'adresse de ce site et collez la clé.',
            'copy'    => 'Copier',
            'copied'  => 'Copiée',
            'site'    => 'Adresse de ce site :',
            'status'  => 'État :',
            'on'      => 'Connecté — dernier contact : %s',
            'off'     => 'Pas encore connecté',
            'regen'   => 'Créer une nouvelle clé',
            'regen_q' => 'L\'ancienne clé ne fonctionnera plus. Continuer ?',
            'done'    => 'Nouvelle clé créée : collez-la dans Jump Blog.',
            'notice'  => 'Jump Blog est actif. <a href="%s">Copiez votre clé</a> pour connecter le site.',
            'set'     => 'Réglages',
            'open'    => 'Ouvrir Jump Blog',
            'blog'    => 'Page du Blog :',
            'bloghome'=> 'Les articles sont affichés sur la page d\'accueil du site.',
            'menuok'  => 'Lien Blog dans le menu principal : OK',
            'menublk' => 'Votre thème utilise l\'Éditeur de site : ajoutez la page Blog au menu via Apparence > Éditeur.',
            'menuno'  => 'Aucun menu principal trouvé : ajoutez la page Blog au menu via Apparence > Menus.',
            'redo'    => 'Vérifier à nouveau la page Blog et le menu',
            'setup_q' => 'Jump Blog peut créer une page « Blog » pour les articles et l\'ajouter au menu principal. Rien n\'est modifié tant que vous ne cliquez pas sur le bouton.',
            'setup'   => 'Créer la page Blog et le lien dans le menu',
            'exists'  => 'Une page « blog » avec son propre contenu existe déjà et n\'a pas été modifiée : choisissez la page des articles dans Réglages > Lecture.',
            'bot'     => 'Utilisateur de la connexion : « Jump Blog », contenu uniquement (articles, images et, pour Jump SEO, produits). Il ne peut pas se connecter ni gérer les extensions, thèmes, utilisateurs ou réglages.',
            'nobot'   => 'L\'utilisateur Jump Blog n\'a pas pu être créé. Rechargez cette page pour réessayer.',
        ),
    );
    $l = substr((string) (function_exists('get_user_locale') ? get_user_locale() : get_locale()), 0, 2);

    return isset($s[$l][$k]) ? $s[$l][$k] : $s['en'][$k];
}

// After an update, an administrator in wp-admin repairs the limited user and its role, if the user was already created.
add_action('admin_init', function () {
    if (!current_user_can('manage_options') || !get_option('jumpblog_bot')) {
        return;
    }
    if (get_option('jumpblog_version') !== JUMPBLOG_VERSION || get_option('jumpblog_caps') !== jumpblog_caps_hash() || !jumpblog_bot_id()) {
        jumpblog_ensure_user();
        update_option('jumpblog_version', JUMPBLOG_VERSION, false);
    }
});

/* ------------------------------------------------------------------ pannello */

add_action('admin_menu', function () {
    add_options_page('Jump Blog', 'Jump Blog', 'manage_options', 'jumpblog', 'jumpblog_page');
});

add_action('admin_enqueue_scripts', function ($hook) {
    if ($hook !== 'settings_page_jumpblog') {
        return;
    }
    wp_register_script('jumpblog-admin', false, array(), JUMPBLOG_VERSION, true);
    wp_enqueue_script('jumpblog-admin');
    wp_add_inline_script('jumpblog-admin', "(function(){var i=document.getElementById('jumpblog-key'),b=document.getElementById('jumpblog-copy'),f=document.getElementById('jumpblog-regen-form');"
        . "if(i){i.addEventListener('click',function(){i.select();});}"
        . "if(b&&i){b.addEventListener('click',function(){i.select();if(navigator.clipboard){navigator.clipboard.writeText(i.value);}else{document.execCommand('copy');}b.textContent=b.getAttribute('data-done');});}"
        . "if(f){f.addEventListener('submit',function(e){if(!window.confirm(f.getAttribute('data-confirm'))){e.preventDefault();}});}})();");
});

add_filter('plugin_action_links_' . plugin_basename(__FILE__), function ($links) {
    array_unshift($links, '<a href="' . esc_url(admin_url('options-general.php?page=jumpblog')) . '">' . esc_html(jumpblog_t('set')) . '</a>');

    return $links;
});

add_action('admin_notices', function () {
    if (!current_user_can('manage_options') || get_option('jumpblog_last_seen')) {
        return;
    }
    $screen = function_exists('get_current_screen') ? get_current_screen() : null;
    if ($screen && $screen->id === 'settings_page_jumpblog') {
        return;
    }
    // Shown only on the Plugins screen (until the site is connected), never on other admin pages.
    if ($screen && $screen->id === 'plugins') {
        echo '<div class="notice notice-info is-dismissible"><p>' . wp_kses_post(sprintf(jumpblog_t('notice'), esc_url(admin_url('options-general.php?page=jumpblog')))) . '</p></div>';
    }
});

function jumpblog_page()
{
    if (!current_user_can('manage_options')) {
        return;
    }
    $msg = '';
    if (isset($_POST['jumpblog_regen']) && check_admin_referer('jumpblog_regen')) {
        update_option('jumpblog_key', jumpblog_new_key(), false);
        delete_option('jumpblog_last_seen');
        $msg = jumpblog_t('done');
    }
    if (isset($_POST['jumpblog_redo']) && check_admin_referer('jumpblog_redo')) {
        jumpblog_setup_blog();
    }
    // The connection user is created here, when the administrator opens the settings page to copy the key.
    $bot = jumpblog_bot_id() ?: jumpblog_ensure_user();
    update_option('jumpblog_version', JUMPBLOG_VERSION, false);
    $setup = (array) get_option('jumpblog_setup');
    $key  = (string) get_option('jumpblog_key');
    if ($key === '') {
        $key = jumpblog_new_key();
        update_option('jumpblog_key', $key, false);
    }
    $seen = (int) get_option('jumpblog_last_seen');
    ?>
    <div class="wrap">
        <h1>Jump Blog</h1>
        <?php if ($msg) : ?><div class="notice notice-success"><p><?php echo esc_html($msg); ?></p></div><?php endif; ?>
        <p style="font-size:14px"><?php echo esc_html(jumpblog_t('intro')); ?></p>
        <div style="background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:20px 24px;max-width:720px">
            <p style="font-size:14px"><b>1.</b> <?php echo esc_html(jumpblog_t('step1')); ?></p>
            <p style="display:flex;gap:8px">
                <input id="jumpblog-key" type="text" readonly value="<?php echo esc_attr($key); ?>" style="flex:1;font-family:monospace;font-size:15px;padding:6px 10px">
                <button type="button" id="jumpblog-copy" class="button button-primary button-large" data-done="<?php echo esc_attr(jumpblog_t('copied')); ?>"><?php echo esc_html(jumpblog_t('copy')); ?></button>
            </p>
            <p style="font-size:14px"><b>2.</b> <?php echo wp_kses_post(jumpblog_t('step2')); ?></p>
            <p><?php echo esc_html(jumpblog_t('site')); ?> <code><?php echo esc_html(home_url()); ?></code></p>
            <p><a class="button" href="<?php echo esc_url(JUMPBLOG_SERVICE . '?r=connect&via=wordpress'); ?>" target="_blank" rel="noopener"><?php echo esc_html(jumpblog_t('open')); ?></a></p>
            <hr>
            <p><?php echo esc_html(jumpblog_t('status')); ?>
                <?php if ($seen) : ?>
                    <b style="color:#008a20"><?php echo esc_html(sprintf(jumpblog_t('on'), wp_date(get_option('date_format') . ' ' . get_option('time_format'), $seen))); ?></b>
                <?php else : ?>
                    <b style="color:#996800"><?php echo esc_html(jumpblog_t('off')); ?></b>
                <?php endif; ?>
            </p>
            <p style="color:#50575e"><?php echo esc_html(jumpblog_t($bot ? 'bot' : 'nobot')); ?></p>
            <hr>
            <?php $done_setup = !empty($setup['page']) || !empty($setup['note']); ?>
            <?php if (!$done_setup) : ?>
                <p><?php echo esc_html(jumpblog_t('setup_q')); ?></p>
            <?php endif; ?>
            <p><?php if (($setup['note'] ?? '') === 'home') : ?>
                <?php echo esc_html(jumpblog_t('bloghome')); ?>
            <?php elseif (($setup['note'] ?? '') === 'exists') : ?>
                <?php echo esc_html(jumpblog_t('exists')); ?>
            <?php elseif (!empty($setup['page'])) : ?>
                <?php echo esc_html(jumpblog_t('blog')); ?> <a href="<?php echo esc_url(get_permalink((int) $setup['page'])); ?>" target="_blank" rel="noopener"><?php echo esc_html(get_permalink((int) $setup['page'])); ?></a>
            <?php endif; ?></p>
            <?php if (($setup['menu'] ?? '') === 'ok') : ?><p><?php echo esc_html(jumpblog_t('menuok')); ?></p>
            <?php elseif (($setup['menu'] ?? '') === 'block') : ?><p><?php echo esc_html(jumpblog_t('menublk')); ?></p>
            <?php elseif (($setup['menu'] ?? '') === 'nomenu') : ?><p><?php echo esc_html(jumpblog_t('menuno')); ?></p><?php endif; ?>
            <form method="post" style="margin-bottom:8px">
                <?php wp_nonce_field('jumpblog_redo'); ?>
                <button class="<?php echo esc_attr($done_setup ? 'button-link' : 'button'); ?>" name="jumpblog_redo" value="1"><?php echo esc_html(jumpblog_t($done_setup ? 'redo' : 'setup')); ?></button>
            </form>
            <form method="post" id="jumpblog-regen-form" data-confirm="<?php echo esc_attr(jumpblog_t('regen_q')); ?>">
                <?php wp_nonce_field('jumpblog_regen'); ?>
                <button class="button-link" name="jumpblog_regen" value="1"><?php echo esc_html(jumpblog_t('regen')); ?></button>
            </form>
        </div>
    </div>
    <?php
}

/* ------------------------------------------------------------------ collegamento con Jump Blog */

/*
 * Jump Blog chiama https://sito/?jumpblog_api=1 (POST JSON) con la chiave.
 * Il plugin esegue la richiesta dentro WordPress, senza passare dalle REST API pubbliche:
 * funziona anche con plugin di sicurezza che le bloccano o che bloccano le password applicazioni.
 */
/* ------------------------------------------------------------------ meta SEO senza plugin SEO */

/** True se è attivo un plugin SEO che gestisce già title e meta description. */
function jumpblog_seo_plugin()
{
    return defined('RANK_MATH_VERSION') || class_exists('RankMath') || defined('WPSEO_VERSION') || defined('AIOSEO_VERSION')
        || defined('SEOPRESS_VERSION') || defined('THE_SEO_FRAMEWORK_VERSION') || class_exists('SQ_Classes_ObjController');
}

function jumpblog_meta($key)
{
    if (!is_singular() || jumpblog_seo_plugin()) {
        return '';
    }
    $id = (int) get_queried_object_id();

    return $id ? trim((string) get_post_meta($id, $key, true)) : '';
}

add_filter('pre_get_document_title', function ($title) {
    $t = jumpblog_meta('_jumpblog_title');

    return $t !== '' ? $t : $title;
}, 20);

add_action('wp_head', function () {
    $t = jumpblog_meta('_jumpblog_title');
    $d = jumpblog_meta('_jumpblog_desc');
    if ($d !== '') {
        echo '<meta name="description" content="' . esc_attr($d) . '">' . "\n";
        echo '<meta property="og:description" content="' . esc_attr($d) . '">' . "\n";
    }
    if ($t !== '') {
        echo '<meta property="og:title" content="' . esc_attr($t) . '">' . "\n";
    }
}, 1);

add_action('wp_loaded', 'jumpblog_api', 1);

function jumpblog_out($code, $data)
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    nocache_headers();
    status_header(200);
    header('Content-Type: application/json; charset=utf-8');
    header('X-Robots-Tag: noindex');
    echo wp_json_encode(array('code' => (int) $code, 'data' => $data, 'plugin' => JUMPBLOG_VERSION));
    exit;
}

/**
 * Only the requests the Jump Blog service needs are accepted:
 * - read: current user, pages, post categories and tags, WooCommerce product categories and products (for internal links);
 * - post categories: create a new one when no existing category fits the article (never edit or delete);
 * - posts: read, create, update;
 * - media: upload the cover image and set its alt text;
 * - WooCommerce products: read and update (Jump SEO, only if the site owner enables it).
 * Everything else is refused, so the key cannot be used to manage users, plugins, settings or delete content.
 */
function jumpblog_route_allowed($method, $route)
{
    $method = strtoupper($method);
    $read   = array('/wp/v2/users/me', '/wp/v2/pages', '/wp/v2/categories', '/wp/v2/tags', '/wp/v2/product_cat', '/wp/v2/product');
    if ($route === '/wp/v2/categories') {
        return in_array($method, array('GET', 'POST'), true); // read, or create a new category
    }
    if (in_array($route, $read, true)) {
        return $method === 'GET';
    }
    if (preg_match('#^/wp/v2/posts(/\\d+)?$#', $route)) {
        return in_array($method, array('GET', 'POST', 'PUT', 'PATCH'), true);
    }
    if ($route === '/wp/v2/media') {
        return $method === 'POST';
    }
    if (preg_match('#^/wp/v2/media/\\d+$#', $route)) {
        return in_array($method, array('GET', 'POST', 'PUT', 'PATCH'), true);
    }
    if (preg_match('#^/wc/v3/products(/\\d+)?$#', $route)) {
        return in_array($method, array('GET', 'PUT', 'PATCH'), true);
    }

    return false;
}

/**
 * Cleans the data received from the Jump Blog service, recursively.
 * HTML fields keep only the HTML allowed in posts (wp_kses_post), address fields are cleaned as URLs,
 * everything else as plain text. Numbers and booleans are kept as they are.
 */
function jumpblog_clean($value, $key = '')
{
    if (is_array($value)) {
        $out = array();
        foreach ($value as $k => $v) {
            $ck       = is_int($k) ? $k : sanitize_key($k);
            $out[$ck] = jumpblog_clean($v, (string) $ck);
        }

        return $out;
    }
    if (is_int($value) || is_float($value) || is_bool($value) || $value === null) {
        return $value;
    }
    $value = (string) $value;
    if (in_array($key, array('content', 'excerpt', 'description', 'short_description', 'caption'), true)) {
        return wp_kses_post($value);
    }
    if (in_array($key, array('src', 'url', 'link', 'source_url'), true)) {
        return esc_url_raw($value);
    }
    if ($key === 'path') {
        // REST route plus query string: keep only URL characters (percent-encoded values are decoded later by parse_str).
        return (string) preg_replace('#[^A-Za-z0-9/_.~?&=%+,:\\[\\]-]#', '', $value);
    }

    return sanitize_text_field($value);
}

function jumpblog_api()
{
    // Server-to-server endpoint: there is no logged-in user and no form, so a nonce cannot be used.
    // Every request is authenticated below with the private site key (hash_equals).
    if (!isset($_GET['jumpblog_api'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        return;
    }
    if (!isset($_SERVER['REQUEST_METHOD']) || strtoupper(sanitize_key(wp_unslash($_SERVER['REQUEST_METHOD']))) !== 'POST') {
        jumpblog_out(200, array('ok' => true, 'name' => 'Jump Blog', 'version' => JUMPBLOG_VERSION));
    }

    // The JSON body is decoded and then every value is sanitized before use (jumpblog_clean).
    $raw = json_decode((string) file_get_contents('php://input'), true);
    $raw = is_array($raw) ? $raw : array();
    $b64 = isset($raw['body_b64']) && is_string($raw['body_b64']) ? $raw['body_b64'] : null; // binary file, validated below
    unset($raw['body_b64']);
    $in  = jumpblog_clean($raw);

    $hdr = isset($_SERVER['HTTP_X_JUMPBLOG_KEY']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_X_JUMPBLOG_KEY'])) : '';
    $got = isset($in['key']) ? (string) $in['key'] : $hdr;
    $key = (string) get_option('jumpblog_key');
    if ($key === '' || $got === '' || !hash_equals($key, $got)) {
        jumpblog_out(401, array('code' => 'jumpblog_bad_key', 'message' => 'Invalid Jump Blog key'));
    }

    // Requests always run as the limited "Jump Blog" user (content only), never as an administrator.
    $uid = jumpblog_bot_id();
    if (!$uid) {
        jumpblog_out(403, array('code' => 'jumpblog_no_user', 'message' => 'The Jump Blog user is missing: an administrator must open Settings > Jump Blog once.'));
    }
    wp_set_current_user($uid);
    update_option('jumpblog_last_seen', time(), false);

    $op = sanitize_key((string) ($in['op'] ?? 'rest'));

    if ($op === 'ping') {
        jumpblog_out(200, array('ok' => true, 'name' => get_bloginfo('name'), 'description' => get_bloginfo('description'), 'url' => home_url(), 'wp' => get_bloginfo('version'), 'version' => JUMPBLOG_VERSION));
    }

    if ($op === 'seo') {
        $id = absint($in['post_id'] ?? 0);
        if (!$id || !get_post($id) || !current_user_can('edit_post', $id)) {
            jumpblog_out(404, array('code' => 'jumpblog_no_post', 'message' => 'Post not found'));
        }
        $title = (string) ($in['meta_title'] ?? '');
        $desc  = (string) ($in['meta_description'] ?? '');
        $kw    = (string) ($in['keyword'] ?? '');
        $done  = array();
        if (defined('RANK_MATH_VERSION') || class_exists('RankMath')) {
            $title !== '' && update_post_meta($id, 'rank_math_title', $title);
            $desc !== '' && update_post_meta($id, 'rank_math_description', $desc);
            $kw !== '' && update_post_meta($id, 'rank_math_focus_keyword', $kw);
            $done[] = 'rankmath';
        }
        if (defined('WPSEO_VERSION')) {
            $title !== '' && update_post_meta($id, '_yoast_wpseo_title', $title);
            $desc !== '' && update_post_meta($id, '_yoast_wpseo_metadesc', $desc);
            $kw !== '' && update_post_meta($id, '_yoast_wpseo_focuskw', $kw);
            $done[] = 'yoast';
        }
        if (defined('AIOSEO_VERSION')) {
            $title !== '' && update_post_meta($id, '_aioseo_title', $title);
            $desc !== '' && update_post_meta($id, '_aioseo_description', $desc);
            $done[] = 'aioseo';
        }
        if (!$done) {
            // No SEO plugin: Jump Blog saves the data and prints it itself on the page.
            $title !== '' && update_post_meta($id, '_jumpblog_title', $title);
            $desc !== '' && update_post_meta($id, '_jumpblog_desc', $desc);
            $kw !== '' && update_post_meta($id, '_jumpblog_kw', $kw);
            $done[] = 'jumpblog';
        }
        jumpblog_out(200, array('ok' => true, 'seo' => $done));
    }

    // op = rest: runs one of the allowed WordPress REST requests internally, as the limited user.
    $method = strtoupper(preg_replace('/[^A-Za-z]/', '', (string) ($in['method'] ?? 'GET')));
    $path   = '/' . ltrim((string) ($in['path'] ?? ''), '/');
    $parts  = explode('?', $path, 2);
    $route  = rtrim(preg_replace('#[^A-Za-z0-9/_-]#', '', $parts[0]), '/');
    $route  = $route === '' ? '/' : $route;
    $query  = array();
    if (isset($parts[1])) {
        parse_str($parts[1], $query);
        $query = jumpblog_clean($query);
    }
    if (!jumpblog_route_allowed($method, $route)) {
        $log   = (array) get_option('jumpblog_blocked', array());
        $log[] = gmdate('Y-m-d H:i') . ' ' . $method . ' ' . $route;
        update_option('jumpblog_blocked', array_slice($log, -20), false);
        jumpblog_out(403, array('code' => 'jumpblog_route_not_allowed', 'message' => 'Request not allowed by the Jump Blog plugin', 'route' => $route));
    }
    $req = new WP_REST_Request($method, $route);
    $req->set_query_params($query);
    if ($b64 !== null && $route === '/wp/v2/media') {
        // Cover image upload: the file bytes are passed to the core media endpoint, which checks the file type
        // and that the user can upload files. Only the Content-Type and Content-Disposition headers are accepted.
        $file = base64_decode($b64, true); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- binary image sent as JSON, not code.
        if ($file === false) {
            jumpblog_out(400, array('code' => 'jumpblog_bad_file', 'message' => 'Invalid file'));
        }
        $req->set_body($file);
        foreach ((array) ($in['headers'] ?? array()) as $h) {
            $hp = explode(':', (string) $h, 2);
            if (count($hp) === 2 && in_array(strtolower(trim($hp[0])), array('content-type', 'content-disposition'), true)) {
                $req->set_header(trim($hp[0]), trim($hp[1]));
            }
        }
    } elseif (isset($in['body']) && is_array($in['body'])) {
        $req->set_header('Content-Type', 'application/json');
        $req->set_body(wp_json_encode($in['body']));
        $req->set_body_params($in['body']);
    }
    $res    = rest_do_request($req);
    $server = rest_get_server();
    $data   = $server->response_to_data($res, false);
    jumpblog_out($res->get_status(), $data);
}

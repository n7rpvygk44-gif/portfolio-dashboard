<?php
// Contrôleur frontal : toutes les adresses du site arrivent ici (voir .htaccess)
// et sont dirigées vers la bonne page.

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

$path = '/' . trim((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// Copie secondaire (ex. alwaysdata) : chaque visiteur est renvoyé vers la même page du site
// officiel (redirection permanente 301). Seul le backoffice /admin reste utilisable ici.
// Réglage « redirect_to » dans la partie « hosts » de config.php.
$requestUri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
if (!empty($config['redirect_to']) && $path !== '/admin' && !str_starts_with($path, '/admin/')
    && str_starts_with($requestUri, '/') && !str_starts_with($requestUri, '//')) {
    header('Location: ' . rtrim($config['redirect_to'], '/') . $requestUri, true, 301);
    exit;
}
$profile = $store->read('profile');

// Variables communes à toutes les pages publiques.
$page = fn (string $title, string $description) => [
    'config' => $config,
    'theme' => $theme,
    'profile' => $profile,
    'path' => $path,
    'title' => $title,
    'description' => $description,
    'canonical' => Seo::url($config, $path),
];

function notFound(array $vars): void
{
    http_response_code(404);
    View::render('pages/404', $vars);
}

// ----- Backoffice -----
if ($config['admin_enabled'] && ($path === '/admin' || str_starts_with($path, '/admin/'))) {
    require ROOT_DIR . '/src/admin_routes.php';
    exit;
}

// ----- Mesure d'audience : reçoit les pages vues envoyées par assets/js/audience.js -----
if ($path === '/api/visite') {
    if ($method === 'POST' && $config['audience_enabled']) {
        $hit = json_decode((string) file_get_contents('php://input', length: 2048), true);
        if (is_array($hit)) {
            (new Audience($store, $config))->record($hit, (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), (string) ($_SERVER['HTTP_HOST'] ?? ''));
        }
    }
    http_response_code(204);
    exit;
}

// ----- Fichiers générés pour le référencement -----
if ($path === '/sitemap.xml') {
    header('Content-Type: application/xml; charset=utf-8');
    echo Seo::sitemap($config, $store);
    exit;
}
if ($path === '/robots.txt') {
    header('Content-Type: text/plain; charset=utf-8');
    echo Seo::robots($config);
    exit;
}

// ----- Pages publiques -----
$name = $profile['nom'] ?? '';

switch (true) {
    case $path === '/':
        $all = $store->read('realisations');
        View::render('pages/home', $page('Accueil', $profile['accroche'] ?? '') + [
            'realisations' => array_slice($all, 0, 3),
            'allRealisations' => $all,
            'competences' => $store->read('competences'),
        ]);
        break;

    case $path === '/parcours':
        View::render('pages/parcours', $page('Parcours', "Formation et parcours de $name."));
        break;

    case $path === '/competences':
        View::render('pages/competences', $page('Compétences', 'Compétences du référentiel BTS SIO SISR, compétences techniques et réalisations associées.') + [
            'competences' => $store->read('competences'),
            'techniques' => $store->read('techniques'),
            'realisations' => $store->read('realisations'),
        ]);
        break;

    case $path === '/realisations':
        View::render('pages/realisations', $page('Réalisations', 'Projets et situations professionnelles réalisés en BTS SIO SISR.') + [
            'realisations' => $store->read('realisations'),
        ]);
        break;

    case (bool) preg_match('#^/realisations/([a-z0-9-]+)$#', $path, $m):
        $item = $store->find('realisations', $m[1]);
        if (!$item) {
            notFound($page('Page introuvable', ''));
            break;
        }
        // Fiches du parcours « Reproduire ce projet », dans l'ordre choisi dans le tableau de bord.
        $kb = Kb::path($item, $store->read('kb'));
        View::render('pages/realisation', $page($item['titre'], $item['resume'] ?? '') + [
            'item' => $item,
            'kb' => $kb,
            'competences' => $store->read('competences'),
            // Onglet « Contexte » : logiciels du projet, rangés par étape de l'environnement personnel.
            'contexte' => Contexte::groupForRealisation($item, $store->read('logiciels'), $store->read('contexte')),
            'steps' => Contexte::steps($store->read('contexte')),
        ]);
        break;

    // ----- Contexte : construire un environnement informatique fondamental, autonome et personnel -----
    case $path === '/contexte':
        $steps = Contexte::steps($store->read('contexte'));
        $title = 'Contexte : construire son environnement informatique personnel';
        $description = 'Les logiciels utilisés dans mes projets, pourquoi je les ai choisis, et les étapes pour créer un environnement informatique fondamental, entièrement autonome et personnel.';
        View::render('pages/contexte', $page($title, $description) + [
            'steps' => $steps,
            'logiciels' => $store->read('logiciels'),
            'realisations' => $store->read('realisations'),
            'jsonLd' => Contexte::jsonLd($config, $steps, $title, $description),
        ]);
        break;

    case (bool) preg_match('#^/contexte/logiciels/([a-z0-9-]+)$#', $path, $m):
        $item = $store->find('logiciels', $m[1]);
        if (!$item) {
            notFound($page('Page introuvable', ''));
            break;
        }
        $steps = Contexte::steps($store->read('contexte'));
        View::render('pages/contexte-logiciel', $page($item['titre'] . ' : rôle, choix et usages', $item['role'] ?? '') + [
            'item' => $item,
            'steps' => $steps,
            'itemSteps' => Contexte::stepsOf($item['slug'], $steps),
            'usedIn' => Contexte::usedIn($item['slug'], $store->read('realisations')),
            'kb' => Contexte::pick($item['kb'] ?? [], $store->read('kb')),
        ]);
        break;

    case (bool) preg_match('#^/contexte/([a-z0-9-]+)$#', $path, $m):
        $item = $store->find('contexte', $m[1]);
        if (!$item) {
            notFound($page('Page introuvable', ''));
            break;
        }
        $steps = Contexte::steps($store->read('contexte'));
        $n = Contexte::position($item['slug'], $steps);
        View::render('pages/contexte-etape', $page('Étape ' . $n . ' : ' . $item['titre'], $item['resume'] ?? '') + [
            'item' => $item,
            'number' => $n,
            'total' => count($steps),
            'previous' => $steps[$n - 2] ?? null,
            'next' => $steps[$n] ?? null,
            'logiciels' => Contexte::pick($item['logiciels'] ?? [], $store->read('logiciels')),
            'kb' => Contexte::pick($item['kb'] ?? [], $store->read('kb')),
            'realisations' => Contexte::realisationsOfStep($item, $store->read('realisations')),
            'toc' => Markdown::headings($item['contenu'] ?? ''),
            'ogType' => 'article',
        ]);
        break;

    case $path === '/synthese':
        View::render('pages/synthese', $page('Tableau de synthèse', 'Tableau de synthèse de l\'épreuve E5 : réalisations et compétences mobilisées.') + [
            'competences' => $store->read('competences'),
            'realisations' => $store->read('realisations'),
        ]);
        break;

    case $path === '/veille':
        View::render('pages/veille', $page('Veille technologique', $profile['sujet_veille'] ?? 'Veille technologique.') + [
            'articles' => $store->read('veille'),
        ]);
        break;

    case (bool) preg_match('#^/veille/([a-z0-9-]+)$#', $path, $m):
        $item = $store->find('veille', $m[1]);
        if (!$item) {
            notFound($page('Page introuvable', ''));
            break;
        }
        View::render('pages/article', $page($item['titre'], $item['resume'] ?? '') + [
            'item' => $item,
            'back' => ['/veille', 'Veille technologique'],
        ]);
        break;

    case $path === '/base-de-connaissances':
        $all = $store->read('kb');
        $q = trim((string) ($_GET['q'] ?? ''));
        $filters = [];
        foreach (Kb::FILTERS as $name) {
            $filters[$name] = trim((string) ($_GET[$name] ?? ''));
        }
        $realisations = $store->read('realisations');
        View::render('pages/kb', $page('Base de connaissances', 'Procédures pas à pas, guides et notions pour reproduire mes réalisations en systèmes, réseaux et cybersécurité.') + [
            'all' => $all,
            'items' => Kb::filter($all, $q, $filters),
            'q' => $q,
            'filters' => $filters,
            'groupBy' => ($_GET['classer'] ?? '') === 'categorie' ? 'categorie' : 'domaine',
            'paths' => array_values(array_filter(array_map(fn ($r) => ['realisation' => $r, 'steps' => Kb::path($r, $all)], $realisations), fn ($p) => $p['steps'])),
        ]);
        break;

    case (bool) preg_match('#^/base-de-connaissances/([a-z0-9-]+)$#', $path, $m):
        $all = $store->read('kb');
        $item = $store->find('kb', $m[1]);
        if (!$item) {
            notFound($page('Page introuvable', ''));
            break;
        }
        $bySlug = array_column($all, null, 'slug');
        View::render('pages/kb-article', $page($item['titre'], $item['resume'] ?? '') + [
            'item' => $item,
            'prerequis' => array_values(array_filter(array_map(fn ($s) => $bySlug[$s] ?? null, $item['prerequis'] ?? []))),
            'usedIn' => Kb::usedIn($item['slug'], $store->read('realisations'), $all),
            'toc' => Markdown::headings($item['contenu'] ?? ''),
            'ogType' => 'article',
            'jsonLd' => Kb::jsonLd($config, $item, $profile),
        ]);
        break;

    case $path === '/contact':
        View::render('pages/contact', $page('Contact', "Contacter $name."));
        break;

    case $path === '/supervision':
        View::render('pages/supervision', $page('Supervision', "Supervision en temps réel des données consommées par le portfolio de $name : flux réseau, latence, fluidité et signaux vitaux."));
        break;

    case $path === '/mentions-legales':
        View::render('pages/mentions-legales', $page('Mentions légales', "Mentions légales et données personnelles du portfolio de $name."));
        break;

    default:
        notFound($page('Page introuvable', ''));
}

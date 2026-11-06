<?php

/*
|--------------------------------------------------------------------------
| URL words per site
|--------------------------------------------------------------------------
|
| Thousands of sites with the very same paths (/jogos/, /blog/…) are an easy
| footprint for linking them as one network. Each site therefore draws its
| own words: a page's slug, where detail pages live, the article section and
| its paging word. The first word of each list is the classic one; picks
| favour the word fewest other sites use. Languages without a list keep the
| page's own default slug. A launched site never changes its addresses.
|
| detail: where a collection's detail pages live. null = under the page that
| lists them (/jogos/fortune-tiger/); a word = its own section (/jogo/fortune-tiger/).
|
*/

return [
    'pages' => [
        'about' => [
            'en' => ['about-us', 'about', 'who-we-are', 'our-brand', 'meet-us', 'about-the-brand', 'the-brand', 'our-company', 'brand', 'get-to-know-us'],
            'pt' => ['sobre-nos', 'sobre', 'quem-somos', 'nossa-marca', 'conheca-nos', 'sobre-a-marca', 'a-marca', 'institucional', 'nossa-empresa', 'marca'],
            'es' => ['sobre-nosotros', 'nosotros', 'quienes-somos', 'nuestra-marca', 'conocenos', 'sobre-la-marca', 'la-marca', 'institucional', 'acerca-de', 'marca'],
        ],
        'brand_story' => [
            'en' => ['our-story', 'story', 'brand-story', 'history', 'our-history', 'how-we-started', 'our-journey', 'timeline', 'origins', 'the-story'],
            'pt' => ['nossa-historia', 'historia', 'historia-da-marca', 'trajetoria', 'nossa-trajetoria', 'como-comecamos', 'nossa-jornada', 'linha-do-tempo', 'origem', 'a-historia'],
            'es' => ['nuestra-historia', 'historia', 'historia-de-la-marca', 'trayectoria', 'nuestra-trayectoria', 'como-empezamos', 'nuestro-camino', 'cronologia', 'origen', 'la-historia'],
        ],
        'company' => [
            'en' => ['company', 'the-company', 'company-info', 'corporate', 'company-profile', 'our-team', 'organisation', 'business-info', 'who-runs-it', 'operator'],
            'pt' => ['empresa', 'a-empresa', 'dados-da-empresa', 'corporativo', 'perfil-da-empresa', 'nossa-equipe', 'organizacao', 'informacoes-da-empresa', 'quem-opera', 'operadora'],
            'es' => ['empresa', 'la-empresa', 'datos-de-la-empresa', 'corporativo', 'perfil-de-la-empresa', 'nuestro-equipo', 'organizacion', 'informacion-de-la-empresa', 'quien-opera', 'operador'],
        ],
        'press' => [
            'en' => ['press', 'media', 'press-and-partners', 'newsroom', 'partners', 'media-kit', 'in-the-media', 'press-room', 'partnerships', 'media-centre'],
            'pt' => ['imprensa', 'midia', 'imprensa-e-parceiros', 'sala-de-imprensa', 'parceiros', 'kit-de-midia', 'na-midia', 'assessoria', 'parcerias-de-midia', 'central-de-midia'],
            'es' => ['prensa', 'medios', 'prensa-y-socios', 'sala-de-prensa', 'socios', 'kit-de-medios', 'en-los-medios', 'comunicacion', 'alianzas-de-medios', 'centro-de-medios'],
        ],
        'official_channels' => [
            'en' => ['official-channels', 'channels', 'official-links', 'follow-us', 'social', 'where-to-find-us', 'verified-channels', 'our-channels', 'social-media', 'stay-connected'],
            'pt' => ['canais-oficiais', 'canais', 'links-oficiais', 'siga-nos', 'redes-sociais', 'onde-nos-encontrar', 'canais-verificados', 'nossos-canais', 'redes', 'fique-conectado'],
            'es' => ['canales-oficiales', 'canales', 'enlaces-oficiales', 'siguenos', 'redes-sociales', 'donde-encontrarnos', 'canales-verificados', 'nuestros-canales', 'redes', 'mantente-conectado'],
        ],
        'contact' => [
            'en' => ['contact', 'contact-us', 'get-in-touch', 'support-contact', 'reach-us', 'talk-to-us', 'contacts', 'write-to-us', 'customer-care', 'say-hello'],
            'pt' => ['contato', 'fale-conosco', 'entre-em-contato', 'contatos', 'atendimento', 'fale-com-a-gente', 'canal-de-contato', 'escreva-para-nos', 'central-de-atendimento', 'suporte-e-contato'],
            'es' => ['contacto', 'contactanos', 'ponte-en-contacto', 'contactos', 'atencion', 'habla-con-nosotros', 'canal-de-contacto', 'escribenos', 'atencion-al-cliente', 'soporte-y-contacto'],
        ],
        'games' => [
            'en' => ['games', 'slots', 'game-library', 'all-games', 'casino-games', 'slot-games', 'play', 'catalogue', 'game-lobby', 'our-games', 'slot-library', 'games-list'],
            'pt' => ['jogos', 'slots', 'caca-niqueis', 'catalogo-de-jogos', 'todos-os-jogos', 'jogos-de-slot', 'biblioteca-de-jogos', 'lista-de-jogos', 'nossos-jogos', 'jogos-de-cassino', 'salao-de-jogos', 'catalogo'],
            'es' => ['juegos', 'slots', 'tragamonedas', 'catalogo-de-juegos', 'todos-los-juegos', 'juegos-de-slot', 'biblioteca-de-juegos', 'lista-de-juegos', 'nuestros-juegos', 'juegos-de-casino', 'sala-de-juegos', 'catalogo'],
        ],
        'game_intro' => [
            'en' => ['game-guides', 'how-the-games-work', 'game-features', 'game-rules-explained', 'about-the-games', 'game-overview', 'features-and-rules', 'inside-the-games', 'game-basics', 'meet-the-games'],
            'pt' => ['conheca-os-jogos', 'como-funcionam-os-jogos', 'recursos-dos-jogos', 'regras-explicadas', 'sobre-os-jogos', 'visao-geral-dos-jogos', 'recursos-e-regras', 'por-dentro-dos-jogos', 'basico-dos-jogos', 'guia-dos-jogos'],
            'es' => ['conoce-los-juegos', 'como-funcionan-los-juegos', 'funciones-de-los-juegos', 'reglas-explicadas', 'sobre-los-juegos', 'resumen-de-los-juegos', 'funciones-y-reglas', 'dentro-de-los-juegos', 'basico-de-los-juegos', 'guia-de-los-juegos'],
        ],
        'mechanics' => [
            'en' => ['game-mechanics', 'mechanics', 'features', 'slot-features', 'bonus-features', 'how-slots-work', 'game-features-explained', 'slot-mechanics', 'feature-guide', 'gameplay-features'],
            'pt' => ['mecanicas-de-jogos', 'mecanicas', 'recursos', 'recursos-de-slots', 'recursos-bonus', 'como-funcionam-os-slots', 'recursos-explicados', 'mecanicas-de-slots', 'guia-de-recursos', 'funcoes-de-jogo'],
            'es' => ['mecanicas-de-juegos', 'mecanicas', 'funciones', 'funciones-de-slots', 'funciones-bonus', 'como-funcionan-los-slots', 'funciones-explicadas', 'mecanicas-de-slots', 'guia-de-funciones', 'funciones-de-juego'],
        ],
        'slot_types' => [
            'en' => ['slot-types', 'game-types', 'categories', 'game-categories', 'types-of-slots', 'slot-categories', 'by-type', 'genres', 'game-genres', 'styles'],
            'pt' => ['tipos-de-slots', 'tipos-de-jogos', 'categorias', 'categorias-de-jogos', 'modalidades', 'categorias-de-slots', 'por-tipo', 'generos', 'generos-de-jogos', 'estilos'],
            'es' => ['tipos-de-slots', 'tipos-de-juegos', 'categorias', 'categorias-de-juegos', 'modalidades', 'categorias-de-slots', 'por-tipo', 'generos', 'generos-de-juegos', 'estilos'],
        ],
        'themes' => [
            'en' => ['game-themes', 'themes', 'slot-themes', 'by-theme', 'theme-collections', 'worlds', 'game-worlds', 'theme-guide', 'topics', 'collections'],
            'pt' => ['temas-de-jogos', 'temas', 'temas-de-slots', 'por-tema', 'colecoes-por-tema', 'universos', 'mundos-dos-jogos', 'guia-de-temas', 'assuntos', 'colecoes'],
            'es' => ['temas-de-juegos', 'temas', 'temas-de-slots', 'por-tema', 'colecciones-por-tema', 'universos', 'mundos-de-juego', 'guia-de-temas', 'tematicas', 'colecciones'],
        ],
        'academy' => [
            'en' => ['slots-guide', 'academy', 'learn', 'knowledge-base', 'slot-school', 'guides', 'learning-centre', 'tips-and-guides', 'slot-basics', 'how-to'],
            'pt' => ['guia-de-slots', 'academia', 'aprenda', 'base-de-conhecimento', 'escola-de-slots', 'guias', 'central-de-aprendizado', 'dicas-e-guias', 'basico-de-slots', 'como-fazer'],
            'es' => ['guia-de-slots', 'academia', 'aprende', 'base-de-conocimiento', 'escuela-de-slots', 'guias', 'centro-de-aprendizaje', 'consejos-y-guias', 'basico-de-slots', 'como-hacer'],
        ],
        'providers' => [
            'en' => ['providers', 'game-providers', 'studios', 'developers', 'game-studios', 'software-providers', 'brands', 'partners', 'suppliers', 'makers'],
            'pt' => ['provedores', 'provedores-de-jogos', 'estudios', 'desenvolvedores', 'estudios-de-jogos', 'fornecedores', 'marcas', 'parceiros', 'fabricantes', 'produtoras'],
            'es' => ['proveedores', 'proveedores-de-juegos', 'estudios', 'desarrolladores', 'estudios-de-juegos', 'proveedores-de-software', 'marcas', 'socios', 'fabricantes', 'productoras'],
        ],
        'promotions' => [
            'en' => ['promotions', 'promos', 'offers', 'bonuses', 'deals', 'rewards', 'special-offers', 'perks', 'bonus-offers', 'current-offers'],
            'pt' => ['promocoes', 'promos', 'ofertas', 'bonus', 'vantagens', 'recompensas', 'ofertas-especiais', 'beneficios', 'bonus-e-ofertas', 'promocoes-atuais'],
            'es' => ['promociones', 'promos', 'ofertas', 'bonos', 'ventajas', 'recompensas', 'ofertas-especiales', 'beneficios', 'bonos-y-ofertas', 'promociones-actuales'],
        ],
        'events' => [
            'en' => ['events', 'tournaments', 'campaigns', 'challenges', 'activities', 'competitions', 'whats-on', 'live-events', 'special-events', 'seasonal-events'],
            'pt' => ['eventos', 'torneios', 'campanhas', 'desafios', 'atividades', 'competicoes', 'agenda', 'eventos-ao-vivo', 'eventos-especiais', 'eventos-da-temporada'],
            'es' => ['eventos', 'torneos', 'campanas', 'desafios', 'actividades', 'competiciones', 'agenda', 'eventos-en-vivo', 'eventos-especiales', 'eventos-de-temporada'],
        ],
        'guide' => [
            'en' => ['beginners-guide', 'getting-started', 'start-here', 'new-players', 'first-steps', 'quick-start', 'beginner', 'how-to-start', 'starter-guide', 'welcome'],
            'pt' => ['guia-para-iniciantes', 'primeiros-passos', 'comece-aqui', 'novos-jogadores', 'como-comecar', 'inicio-rapido', 'iniciantes', 'guia-inicial', 'para-iniciantes', 'bem-vindo'],
            'es' => ['guia-para-principiantes', 'primeros-pasos', 'empieza-aqui', 'nuevos-jugadores', 'como-empezar', 'inicio-rapido', 'principiantes', 'guia-inicial', 'para-principiantes', 'bienvenida'],
        ],
        'help' => [
            'en' => ['help', 'faq', 'support', 'help-centre', 'questions', 'answers', 'help-and-faq', 'assistance', 'support-centre', 'common-questions'],
            'pt' => ['ajuda', 'faq', 'suporte', 'central-de-ajuda', 'perguntas', 'duvidas', 'perguntas-frequentes', 'atendimento', 'central-de-suporte', 'duvidas-frequentes'],
            'es' => ['ayuda', 'faq', 'soporte', 'centro-de-ayuda', 'preguntas', 'dudas', 'preguntas-frecuentes', 'asistencia', 'centro-de-soporte', 'dudas-frecuentes'],
        ],
        'notices' => [
            'en' => ['notices', 'announcements', 'updates', 'service-status', 'status', 'bulletin', 'notice-board', 'service-updates', 'alerts', 'whats-new'],
            'pt' => ['avisos', 'comunicados', 'atualizacoes', 'status-do-servico', 'status', 'boletim', 'mural-de-avisos', 'informes', 'alertas', 'novidades-do-servico'],
            'es' => ['avisos', 'comunicados', 'actualizaciones', 'estado-del-servicio', 'estado', 'boletin', 'tablon-de-avisos', 'informes', 'alertas', 'novedades-del-servicio'],
        ],
        'download' => [
            'en' => ['download', 'app', 'get-the-app', 'mobile-app', 'install', 'apps', 'download-app', 'mobile', 'android-ios', 'app-download'],
            'pt' => ['baixar', 'app', 'baixe-o-app', 'aplicativo', 'instalar', 'apps', 'baixar-app', 'celular', 'android-ios', 'download'],
            'es' => ['descargar', 'app', 'descarga-la-app', 'aplicacion', 'instalar', 'apps', 'descargar-app', 'movil', 'android-ios', 'descarga'],
        ],
        'security' => [
            'en' => ['security', 'safety', 'account-safety', 'data-security', 'stay-safe', 'security-centre', 'protection', 'safe-play', 'trust-and-safety', 'secure'],
            'pt' => ['seguranca', 'protecao', 'seguranca-da-conta', 'seguranca-de-dados', 'fique-seguro', 'central-de-seguranca', 'privacidade-e-seguranca', 'jogo-seguro', 'confianca-e-seguranca', 'seguro'],
            'es' => ['seguridad', 'proteccion', 'seguridad-de-la-cuenta', 'seguridad-de-datos', 'mantente-seguro', 'centro-de-seguridad', 'privacidad-y-seguridad', 'juego-seguro', 'confianza-y-seguridad', 'seguro'],
        ],
        'fairness' => [
            'en' => ['fairness', 'fair-play', 'fair-gaming', 'rng', 'how-results-work', 'transparency', 'game-fairness', 'random-results', 'honest-play', 'integrity'],
            'pt' => ['jogo-justo', 'jogo-limpo', 'justica', 'rng', 'como-funcionam-os-resultados', 'transparencia', 'justica-dos-jogos', 'resultados-aleatorios', 'jogo-honesto', 'integridade'],
            'es' => ['juego-justo', 'juego-limpio', 'justicia', 'rng', 'como-funcionan-los-resultados', 'transparencia', 'justicia-de-los-juegos', 'resultados-aleatorios', 'juego-honesto', 'integridad'],
        ],
        'responsible' => [
            'en' => ['responsible-gaming', 'responsible-play', 'play-responsibly', 'safer-play', 'healthy-play', 'player-care', 'play-safe', 'gaming-limits', 'responsibility', 'wellbeing'],
            'pt' => ['jogo-responsavel', 'jogue-com-responsabilidade', 'jogo-consciente', 'jogo-saudavel', 'cuidado-com-o-jogador', 'jogue-seguro', 'limites-de-jogo', 'responsabilidade', 'bem-estar', 'jogo-equilibrado'],
            'es' => ['juego-responsable', 'juega-con-responsabilidad', 'juego-consciente', 'juego-saludable', 'cuidado-del-jugador', 'juega-seguro', 'limites-de-juego', 'responsabilidad', 'bienestar', 'juego-equilibrado'],
        ],
        'community' => [
            'en' => ['community', 'players', 'player-community', 'club', 'fan-zone', 'join-the-community', 'player-hub', 'our-community', 'social-club', 'meetups'],
            'pt' => ['comunidade', 'jogadores', 'comunidade-de-jogadores', 'clube', 'area-dos-fas', 'participe', 'espaco-do-jogador', 'nossa-comunidade', 'clube-social', 'encontros'],
            'es' => ['comunidad', 'jugadores', 'comunidad-de-jugadores', 'club', 'zona-de-fans', 'unete', 'espacio-del-jugador', 'nuestra-comunidad', 'club-social', 'encuentros'],
        ],
        'business' => [
            'en' => ['business', 'partnerships', 'partner-with-us', 'affiliates', 'b2b', 'work-with-us', 'business-enquiries', 'collaborate', 'for-partners', 'cooperation'],
            'pt' => ['parcerias', 'negocios', 'seja-parceiro', 'afiliados', 'b2b', 'trabalhe-conosco', 'contato-comercial', 'colabore', 'para-parceiros', 'cooperacao'],
            'es' => ['alianzas', 'negocios', 'se-nuestro-socio', 'afiliados', 'b2b', 'trabaja-con-nosotros', 'contacto-comercial', 'colabora', 'para-socios', 'cooperacion'],
        ],
        'search' => [
            'en' => ['search', 'find', 'search-games', 'lookup', 'find-a-game', 'explore', 'search-site', 'quick-search'],
            'pt' => ['buscar', 'busca', 'pesquisar', 'pesquisa', 'encontrar', 'procurar', 'buscar-jogos', 'explorar'],
            'es' => ['buscar', 'busqueda', 'encontrar', 'explorar', 'buscar-juegos', 'buscador', 'localizar', 'busqueda-rapida'],
        ],
        'terms' => [
            'en' => ['terms-of-service', 'terms', 'terms-and-conditions', 'terms-of-use', 'user-agreement', 'conditions', 'tos', 'legal-terms'],
            'pt' => ['termos-de-servico', 'termos', 'termos-e-condicoes', 'termos-de-uso', 'condicoes-de-uso', 'acordo-de-usuario', 'condicoes-gerais', 'termos-legais'],
            'es' => ['terminos-de-servicio', 'terminos', 'terminos-y-condiciones', 'terminos-de-uso', 'condiciones-de-uso', 'acuerdo-de-usuario', 'condiciones-generales', 'terminos-legales'],
        ],
        'privacy' => [
            'en' => ['privacy-policy', 'privacy', 'data-privacy', 'privacy-notice', 'your-privacy', 'data-protection', 'privacy-statement', 'personal-data'],
            'pt' => ['politica-de-privacidade', 'privacidade', 'aviso-de-privacidade', 'sua-privacidade', 'protecao-de-dados', 'lgpd', 'dados-pessoais', 'declaracao-de-privacidade'],
            'es' => ['politica-de-privacidad', 'privacidad', 'aviso-de-privacidad', 'tu-privacidad', 'proteccion-de-datos', 'datos-personales', 'declaracion-de-privacidad', 'aviso-legal-de-privacidad'],
        ],
        'cookies' => [
            'en' => ['cookie-policy', 'cookies', 'cookie-notice', 'cookie-settings', 'use-of-cookies', 'cookies-policy', 'tracking-policy', 'cookie-info'],
            'pt' => ['politica-de-cookies', 'cookies', 'aviso-de-cookies', 'uso-de-cookies', 'configuracoes-de-cookies', 'sobre-cookies', 'politica-de-rastreamento', 'info-cookies'],
            'es' => ['politica-de-cookies', 'cookies', 'aviso-de-cookies', 'uso-de-cookies', 'configuracion-de-cookies', 'sobre-cookies', 'politica-de-rastreo', 'info-cookies'],
        ],
        'bonus_terms' => [
            'en' => ['bonus-terms', 'promotion-terms', 'offer-terms', 'bonus-rules', 'promo-terms', 'bonus-conditions', 'reward-terms', 'offer-rules'],
            'pt' => ['termos-de-bonus', 'regras-de-promocoes', 'termos-das-ofertas', 'regras-de-bonus', 'condicoes-de-bonus', 'termos-promocionais', 'regras-das-recompensas', 'condicoes-das-ofertas'],
            'es' => ['terminos-de-bonos', 'reglas-de-promociones', 'terminos-de-ofertas', 'reglas-de-bonos', 'condiciones-de-bonos', 'terminos-promocionales', 'reglas-de-recompensas', 'condiciones-de-ofertas'],
        ],
        'game_terms' => [
            'en' => ['game-rules', 'rules', 'gaming-rules', 'game-terms', 'rules-of-play', 'play-rules', 'house-rules', 'game-policy'],
            'pt' => ['regras-dos-jogos', 'regras', 'regras-de-jogo', 'termos-dos-jogos', 'regulamento', 'regulamento-dos-jogos', 'normas-de-jogo', 'politica-de-jogos'],
            'es' => ['reglas-de-los-juegos', 'reglas', 'reglas-de-juego', 'terminos-de-los-juegos', 'reglamento', 'reglamento-de-juegos', 'normas-de-juego', 'politica-de-juegos'],
        ],
        'regions' => [
            'en' => ['restricted-regions', 'restricted-countries', 'availability', 'where-we-operate', 'regional-restrictions', 'service-regions', 'country-availability', 'coverage'],
            'pt' => ['regioes-restritas', 'paises-restritos', 'disponibilidade', 'onde-atuamos', 'restricoes-regionais', 'regioes-atendidas', 'disponibilidade-por-pais', 'cobertura'],
            'es' => ['regiones-restringidas', 'paises-restringidos', 'disponibilidad', 'donde-operamos', 'restricciones-regionales', 'regiones-de-servicio', 'disponibilidad-por-pais', 'cobertura'],
        ],
        'ip' => [
            'en' => ['intellectual-property', 'copyright', 'trademarks', 'ip-policy', 'copyright-notice', 'brand-assets', 'legal-notice', 'ownership'],
            'pt' => ['propriedade-intelectual', 'direitos-autorais', 'marcas-registradas', 'politica-de-pi', 'aviso-de-direitos', 'uso-da-marca', 'aviso-legal', 'titularidade'],
            'es' => ['propiedad-intelectual', 'derechos-de-autor', 'marcas-registradas', 'politica-de-pi', 'aviso-de-derechos', 'uso-de-la-marca', 'aviso-legal', 'titularidad'],
        ],
        'accessibility' => [
            'en' => ['accessibility', 'accessibility-statement', 'access-for-all', 'inclusive-design', 'a11y', 'accessible-site', 'accessibility-help', 'usability'],
            'pt' => ['acessibilidade', 'declaracao-de-acessibilidade', 'acesso-para-todos', 'design-inclusivo', 'site-acessivel', 'ajuda-de-acessibilidade', 'inclusao-digital', 'usabilidade'],
            'es' => ['accesibilidad', 'declaracion-de-accesibilidad', 'acceso-para-todos', 'diseno-inclusivo', 'sitio-accesible', 'ayuda-de-accesibilidad', 'inclusion-digital', 'usabilidad'],
        ],
        'sitemap' => [
            'en' => ['sitemap', 'site-map', 'all-pages', 'site-index', 'directory', 'page-index', 'overview', 'navigation'],
            'pt' => ['mapa-do-site', 'mapa', 'todas-as-paginas', 'indice-do-site', 'diretorio', 'indice', 'visao-geral', 'navegacao'],
            'es' => ['mapa-del-sitio', 'mapa', 'todas-las-paginas', 'indice-del-sitio', 'directorio', 'indice', 'vista-general', 'navegacion'],
        ],
    ],

    // Detail pages of a collection: null (under its list page) or their own section word.
    'detail' => [
        'game' => [
            'en' => [null, null, 'game', 'slot', 'play', 'title', 'g'],
            'pt' => [null, null, 'jogo', 'slot', 'jogar', 'titulo', 'j'],
            'es' => [null, null, 'juego', 'slot', 'jugar', 'titulo', 'j'],
        ],
        'provider' => [
            'en' => [null, null, 'provider', 'studio', 'developer', 'brand'],
            'pt' => [null, null, 'provedor', 'estudio', 'desenvolvedor', 'fornecedor'],
            'es' => [null, null, 'proveedor', 'estudio', 'desarrollador', 'marca'],
        ],
        'promotion' => [
            'en' => [null, null, 'promo', 'offer', 'bonus', 'deal'],
            'pt' => [null, null, 'promo', 'oferta', 'bonus', 'promocao'],
            'es' => [null, null, 'promo', 'oferta', 'bono', 'promocion'],
        ],
        'event' => [
            'en' => [null, null, 'event', 'tournament', 'campaign'],
            'pt' => [null, null, 'evento', 'torneio', 'campanha'],
            'es' => [null, null, 'evento', 'torneo', 'campana'],
        ],
        'notice' => [
            'en' => [null, null, 'notice', 'announcement', 'update'],
            'pt' => [null, null, 'aviso', 'comunicado', 'informe'],
            'es' => [null, null, 'aviso', 'comunicado', 'informe'],
        ],
        'news' => [
            'en' => [null, null, 'story', 'update', 'item'],
            'pt' => [null, null, 'nota', 'novidade', 'materia'],
            'es' => [null, null, 'nota', 'novedad', 'noticia'],
        ],
    ],

    // The article section, its paging word, and where single articles live (null = under the section).
    'blog' => [
        'en' => ['blog', 'news', 'articles', 'stories', 'insights', 'journal', 'magazine', 'updates', 'posts', 'reads', 'notes', 'library'],
        'pt' => ['blog', 'noticias', 'artigos', 'novidades', 'conteudos', 'materias', 'revista', 'diario', 'posts', 'leituras', 'informativo', 'editorial'],
        'es' => ['blog', 'noticias', 'articulos', 'novedades', 'contenidos', 'actualidad', 'revista', 'diario', 'posts', 'lecturas', 'informativo', 'editorial'],
    ],
    'paging' => [
        'en' => ['page', 'p', 'pg', 'list'],
        'pt' => ['page', 'pagina', 'p', 'pg'],
        'es' => ['page', 'pagina', 'p', 'pg'],
    ],
    'article' => [
        'en' => [null, null, null, 'article', 'post', 'read', 'story'],
        'pt' => [null, null, null, 'artigo', 'post', 'leia', 'materia'],
        'es' => [null, null, null, 'articulo', 'post', 'lee', 'nota'],
    ],
];

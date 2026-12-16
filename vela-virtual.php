<?php
/**
 * Plugin Name: Vela Virtual
 * Description: Mural de velas virtuais com GIF animado que diminui a cada dia (7 dias), pedidos em popup, botão Rezar, compartilhamento e envio do card da vela por e-mail e WhatsApp (API configurável).
 * Version: 1.3.4
 * Author: Grupo Perussi
 * Author URI: https://grupoperussi.cloud
 * Text Domain: vela-virtual
 */

if (!defined('ABSPATH')) {
    exit;
}

define('VV_VERSION', '1.3.4');
define('VV_DIR', plugin_dir_path(__FILE__));
define('VV_URL', plugin_dir_url(__FILE__));

/* -------------------------------------------------------------------------
 * Ativação: cria a tabela de velas
 * ---------------------------------------------------------------------- */
register_activation_hook(__FILE__, 'vv_ativar');
function vv_ativar() {
    global $wpdb;
    $tabela = $wpdb->prefix . 'velas_virtuais';
    $charset = $wpdb->get_charset_collate();
    $sql = "CREATE TABLE $tabela (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        token VARCHAR(32) NOT NULL,
        nome_quem_pede VARCHAR(120) NOT NULL,
        nome_para_quem VARCHAR(120) NOT NULL,
        intencao TEXT NOT NULL,
        cidade VARCHAR(120) NOT NULL DEFAULT '',
        estado CHAR(2) NOT NULL DEFAULT '',
        paroquia VARCHAR(160) NOT NULL DEFAULT '',
        email VARCHAR(190) NOT NULL DEFAULT '',
        whatsapp VARCHAR(20) NOT NULL DEFAULT '',
        mostrar_mural TINYINT(1) NOT NULL DEFAULT 1,
        aprovado TINYINT(1) NOT NULL DEFAULT 1,
        rezas INT UNSIGNED NOT NULL DEFAULT 0,
        aceite_privacidade TINYINT(1) NOT NULL DEFAULT 0,
        aceite_lgpd TINYINT(1) NOT NULL DEFAULT 0,
        aceite_ip VARCHAR(45) NOT NULL DEFAULT '',
        aceite_em DATETIME NULL,
        criado_em DATETIME NOT NULL,
        expira_em DATETIME NOT NULL,
        PRIMARY KEY (id),
        UNIQUE KEY token (token),
        KEY expira_em (expira_em),
        KEY mural (mostrar_mural, aprovado)
    ) $charset;";
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta($sql);
    update_option('vela_virtual_versao', VV_VERSION, false);
}

/* Atualização de versão: garante colunas novas ao trocar o zip sem reativar */
add_action('plugins_loaded', 'vv_maybe_upgrade');
function vv_maybe_upgrade() {
    if (get_option('vela_virtual_versao') !== VV_VERSION) {
        vv_ativar();
    }
}

function vv_estados() {
    return array(
        'AC' => 'AC — Acre', 'AL' => 'AL — Alagoas', 'AP' => 'AP — Amapá',
        'AM' => 'AM — Amazonas', 'BA' => 'BA — Bahia', 'CE' => 'CE — Ceará',
        'DF' => 'DF — Distrito Federal', 'ES' => 'ES — Espírito Santo',
        'GO' => 'GO — Goiás', 'MA' => 'MA — Maranhão', 'MT' => 'MT — Mato Grosso',
        'MS' => 'MS — Mato Grosso do Sul', 'MG' => 'MG — Minas Gerais',
        'PA' => 'PA — Pará', 'PB' => 'PB — Paraíba', 'PR' => 'PR — Paraná',
        'PE' => 'PE — Pernambuco', 'PI' => 'PI — Piauí', 'RJ' => 'RJ — Rio de Janeiro',
        'RN' => 'RN — Rio Grande do Norte', 'RS' => 'RS — Rio Grande do Sul',
        'RO' => 'RO — Rondônia', 'RR' => 'RR — Roraima', 'SC' => 'SC — Santa Catarina',
        'SP' => 'SP — São Paulo', 'SE' => 'SE — Sergipe', 'TO' => 'TO — Tocantins',
    );
}

/**
 * Cidades oficiais do estado (API do IBGE), com cache de 30 dias.
 * Nomes padronizados = relatórios perfeitos, sem variações de digitação.
 */
function vv_cidades_estado($uf) {
    $uf = strtoupper((string) $uf);
    if (!array_key_exists($uf, vv_estados())) {
        return array();
    }
    $cache = get_transient('vv_cidades_' . $uf);
    if (is_array($cache) && $cache) {
        return $cache;
    }
    $resposta = wp_remote_get(
        'https://servicodados.ibge.gov.br/api/v1/localidades/estados/' . $uf . '/municipios',
        array('timeout' => 15)
    );
    if (is_wp_error($resposta) || wp_remote_retrieve_response_code($resposta) !== 200) {
        return array();
    }
    $dados = json_decode(wp_remote_retrieve_body($resposta), true);
    if (!is_array($dados)) {
        return array();
    }
    $nomes = array();
    foreach ($dados as $municipio) {
        if (!empty($municipio['nome'])) {
            $nomes[] = $municipio['nome'];
        }
    }
    usort($nomes, function ($a, $b) {
        return strcmp(remove_accents(mb_strtolower($a)), remove_accents(mb_strtolower($b)));
    });
    if ($nomes) {
        set_transient('vv_cidades_' . $uf, $nomes, 30 * DAY_IN_SECONDS);
    }
    return $nomes;
}

add_action('wp_ajax_vv_cidades', 'vv_ajax_cidades');
add_action('wp_ajax_nopriv_vv_cidades', 'vv_ajax_cidades');
function vv_ajax_cidades() {
    check_ajax_referer('vela_virtual', 'nonce');
    $uf = isset($_POST['uf']) ? strtoupper(sanitize_text_field(wp_unslash($_POST['uf']))) : '';
    wp_send_json_success(array('cidades' => vv_cidades_estado($uf)));
}

/* -------------------------------------------------------------------------
 * Opções
 * ---------------------------------------------------------------------- */
function vv_opcoes() {
    $padrao = array(
        'dias'               => 7,
        'por_pagina'         => 12,
        'exigir_aprovacao'   => 0,
        'nome_site'          => '',
        'url_privacidade'    => '',
        'url_pagina'         => '',
        'texto_intro'        => 'Acenda uma vela virtual por alguém que você ama. Ela permanece acesa por 7 dias, diminuindo um pouco a cada dia, e você pode compartilhá-la com quem quiser.',
        'email_remetente_nome' => '',
        'email_remetente'    => '',
        'whatsapp_ativo'     => 0,
        'whatsapp_url'       => 'https://atendimento.grupoperussi.cloud/backend/api/messages/send',
        'whatsapp_token'     => '',
        'whatsapp_fila'      => '',
        'whatsapp_modelo'    => "Olá, {nome}! Sua vela virtual para {para} foi acesa e ficará acesa por {dias} dias.\n\nIntenção: \"{intencao}\"\n\nVeja e compartilhe sua vela: {link}",
    );
    $opcoes = get_option('vela_virtual_opcoes', array());
    if (!is_array($opcoes)) {
        $opcoes = array();
    }
    return array_merge($padrao, $opcoes);
}

function vv_nome_site() {
    $op = vv_opcoes();
    return $op['nome_site'] !== '' ? $op['nome_site'] : get_bloginfo('name');
}

function vv_url_privacidade() {
    $op = vv_opcoes();
    if ($op['url_privacidade'] !== '') {
        return $op['url_privacidade'];
    }
    $url = function_exists('get_privacy_policy_url') ? get_privacy_policy_url() : '';
    return $url ? $url : home_url('/politica-de-privacidade/');
}

function vv_url_pagina() {
    $op = vv_opcoes();
    if ($op['url_pagina'] !== '') {
        return $op['url_pagina'];
    }
    $salva = get_option('vela_virtual_pagina_url', '');
    return $salva ? $salva : home_url('/');
}

function vv_link_vela($token) {
    return add_query_arg('vela', $token, vv_url_pagina());
}

function vv_tabela() {
    global $wpdb;
    return $wpdb->prefix . 'velas_virtuais';
}

/* -------------------------------------------------------------------------
 * Utilidades
 * ---------------------------------------------------------------------- */
/* Nome completo de quem é a vela e de quem acendeu, como foi digitado
 * (nomes compostos aparecem inteiros no card, no popup e no compartilhamento). */
function vv_nome_completo($nome) {
    return trim(preg_replace('/\s+/', ' ', (string) $nome));
}

function vv_dias_restantes($vela) {
    $agora = current_time('timestamp');
    $expira = strtotime($vela->expira_em);
    if (!$expira || $expira <= $agora) {
        return 0;
    }
    $dias = (int) ceil(($expira - $agora) / DAY_IN_SECONDS);
    $op = vv_opcoes();
    return max(1, min((int) $op['dias'], $dias));
}

function vv_texto_dias($dias) {
    if ($dias <= 0) {
        return 'Vela apagada';
    }
    if ($dias === 1) {
        return 'Falta 1 dia para apagar';
    }
    return 'Faltam ' . $dias . ' dias para apagar';
}

function vv_gif_vela($dias) {
    $dias = max(1, min(7, (int) $dias));
    return VV_URL . 'assets/img/vela-' . $dias . '.gif';
}

function vv_normalizar_whatsapp($numero) {
    $digitos = preg_replace('/\D+/', '', (string) $numero);
    // Prefixo internacional 00 e zeros a esquerda (0 + DDD).
    if (strpos($digitos, '00') === 0) {
        $digitos = substr($digitos, 2);
    }
    $digitos = ltrim($digitos, '0');
    // Codigo do pais 55 duplicado (copiar/colar do historico do telefone):
    // 55 55 17 99999-9999 (15 digitos) vira 55 17 99999-9999 (13).
    // So remove enquanto sobrar outro 55 e o total passar de 13 digitos,
    // para nao quebrar numero legitimo com DDD 55 (55 + 55 + 9 digitos = 13).
    while (strlen($digitos) > 13 && strpos($digitos, '55') === 0) {
        $resto = substr($digitos, 2);
        if (strpos($resto, '55') !== 0) {
            break;
        }
        $digitos = $resto;
    }
    if (strlen($digitos) === 10 || strlen($digitos) === 11) {
        $digitos = '55' . $digitos;
    }
    return $digitos;
}

function vv_ip_visitante() {
    $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
    return substr($ip, 0, 45);
}

function vv_buscar_vela_token($token) {
    global $wpdb;
    $token = sanitize_text_field($token);
    if ($token === '') {
        return null;
    }
    return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . vv_tabela() . ' WHERE token = %s', $token));
}

function vv_total_acesas() {
    global $wpdb;
    $agora = current_time('mysql');
    return (int) $wpdb->get_var($wpdb->prepare(
        'SELECT COUNT(*) FROM ' . vv_tabela() . ' WHERE mostrar_mural = 1 AND aprovado = 1 AND expira_em > %s',
        $agora
    ));
}

/* -------------------------------------------------------------------------
 * Assets (CSS/JS) — carregados só quando o shortcode está na página
 * ---------------------------------------------------------------------- */
add_action('wp_enqueue_scripts', 'vv_registrar_assets');
function vv_registrar_assets() {
    wp_register_style('vela-virtual', VV_URL . 'assets/vela-virtual.css', array(), VV_VERSION);
    wp_register_script('vela-virtual', VV_URL . 'assets/vela-virtual.js', array(), VV_VERSION, true);
    wp_localize_script('vela-virtual', 'VV', array(
        'ajax'  => admin_url('admin-ajax.php'),
        'nonce' => wp_create_nonce('vela_virtual'),
    ));
}

/* -------------------------------------------------------------------------
 * Shortcode [vela_virtual]
 * ---------------------------------------------------------------------- */
add_shortcode('vela_virtual', 'vv_shortcode');
function vv_shortcode() {
    wp_enqueue_style('vela-virtual');
    wp_enqueue_script('vela-virtual');

    // Lembra a URL desta página para montar os links de compartilhamento.
    $permalink = get_permalink();
    if ($permalink) {
        update_option('vela_virtual_pagina_url', $permalink, false);
    }

    $op = vv_opcoes();
    $total = vv_total_acesas();
    $mural = vv_render_mural(1, '');

    ob_start();
    ?>
    <div class="vv-wrap" id="vv-wrap">
        <section class="vv-card vv-hero">
            <img class="vv-vela-img vv-vela-hero" src="<?php echo esc_url(vv_gif_vela($op['dias'])); ?>" alt="Vela acesa" width="120" height="160">
            <h2 class="vv-hero-titulo">Acenda uma vela</h2>
            <p class="vv-hero-texto"><?php echo esc_html($op['texto_intro']); ?></p>
            <div class="vv-contador"><span id="vv-total"><?php echo esc_html(number_format_i18n($total)); ?></span> velas acesas
                <small>velas públicas acesas agora</small>
            </div>
            <button type="button" class="vv-btn vv-btn-navy" data-vv-abrir-form>Acender minha vela</button>
        </section>

        <div class="vv-busca">
            <label for="vv-busca-input">Buscar por nome</label>
            <div class="vv-busca-flex">
                <input type="search" id="vv-busca-input" class="vv-input" placeholder="Nome de quem recebe ou de quem acendeu">
                <button type="button" class="vv-btn vv-btn-buscar" id="vv-busca-btn">Buscar</button>
            </div>
        </div>

        <div id="vv-mural"><?php echo $mural; // phpcs:ignore WordPress.Security.EscapeOutput -- HTML montado com escapes internos ?></div>

        <section class="vv-card vv-faixa">
            <h3 class="vv-faixa-titulo">Como a vela diminui em <?php echo esc_html($op['dias']); ?> dias</h3>
            <p class="vv-faixa-texto">A chama fica acesa o tempo todo — a cada dia a vela fica um pouco menor, até apagar no último dia.</p>
            <div class="vv-faixa-velas">
                <?php for ($d = (int) $op['dias']; $d >= 1; $d--) : ?>
                    <div class="vv-faixa-dia">
                        <img class="vv-vela-img" src="<?php echo esc_url(vv_gif_vela($d)); ?>" alt="Vela faltando <?php echo esc_attr($d); ?> dias" loading="lazy">
                        <small><?php echo $d === (int) $op['dias'] ? 'Dia 1' : ($d === 1 ? 'Último dia' : 'Faltam ' . $d); ?></small>
                    </div>
                <?php endfor; ?>
            </div>
        </section>

        <div class="vv-credito">Desenvolvido por <a href="https://grupoperussi.cloud" target="_blank" rel="noopener">Grupo Perussi — grupoperussi.cloud</a></div>

        <?php echo vv_render_popup_form(); // phpcs:ignore ?>
        <div class="vv-overlay" id="vv-overlay-detalhe" hidden>
            <div class="vv-modal" role="dialog" aria-modal="true" aria-label="Detalhes da vela">
                <button type="button" class="vv-x" data-vv-fechar aria-label="Fechar janela">&times;</button>
                <div id="vv-detalhe-conteudo"></div>
            </div>
        </div>
        <div class="vv-toast" id="vv-toast" hidden></div>
    </div>
    <?php
    return ob_get_clean();
}

function vv_render_mural($pagina, $busca) {
    global $wpdb;
    $op = vv_opcoes();
    $por_pagina = max(1, (int) $op['por_pagina']);
    $pagina = max(1, (int) $pagina);
    $agora = current_time('mysql');
    $tabela = vv_tabela();

    $where = 'mostrar_mural = 1 AND aprovado = 1 AND expira_em > %s';
    $params = array($agora);
    if ($busca !== '') {
        $like = '%' . $wpdb->esc_like($busca) . '%';
        $where .= ' AND (nome_para_quem LIKE %s OR nome_quem_pede LIKE %s)';
        $params[] = $like;
        $params[] = $like;
    }

    $total = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $tabela WHERE $where", $params));
    $paginas = max(1, (int) ceil($total / $por_pagina));
    if ($pagina > $paginas) {
        $pagina = $paginas;
    }
    $offset = ($pagina - 1) * $por_pagina;

    $params_lista = array_merge($params, array($por_pagina, $offset));
    $velas = $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM $tabela WHERE $where ORDER BY criado_em DESC LIMIT %d OFFSET %d",
        $params_lista
    ));

    ob_start();
    ?>
    <div class="vv-status"><?php echo esc_html(number_format_i18n($total)); ?> velas públicas acesas · Página <?php echo esc_html($pagina); ?> de <?php echo esc_html($paginas); ?></div>
    <div class="vv-grid">
        <?php if (!$velas) : ?>
            <div class="vv-vazio"><?php echo $busca !== '' ? 'Nenhuma vela encontrada para esse nome.' : 'Nenhuma vela acesa no momento. Acenda a primeira!'; ?></div>
        <?php endif; ?>
        <?php foreach ($velas as $vela) : ?>
            <?php echo vv_render_cartao($vela); // phpcs:ignore ?>
        <?php endforeach; ?>
    </div>
    <?php if ($paginas > 1) : ?>
        <nav class="vv-paginas" aria-label="Páginas do mural">
            <?php
            $inicio = max(1, $pagina - 2);
            $fim = min($paginas, $pagina + 2);
            if ($inicio > 1) {
                echo '<button type="button" data-vv-pagina="1">1</button><span>…</span>';
            }
            for ($p = $inicio; $p <= $fim; $p++) {
                if ($p === $pagina) {
                    echo '<b>' . esc_html($p) . '</b>';
                } else {
                    echo '<button type="button" data-vv-pagina="' . esc_attr($p) . '">' . esc_html($p) . '</button>';
                }
            }
            if ($fim < $paginas) {
                echo '<span>…</span><button type="button" data-vv-pagina="' . esc_attr($paginas) . '">' . esc_html($paginas) . '</button>';
            }
            if ($pagina < $paginas) {
                echo '<button type="button" data-vv-pagina="' . esc_attr($pagina + 1) . '">Próxima →</button>';
            }
            ?>
        </nav>
    <?php endif; ?>
    <?php
    return ob_get_clean();
}

function vv_render_cartao($vela) {
    $dias = vv_dias_restantes($vela);
    ob_start();
    ?>
    <article class="vv-vela">
        <div class="vv-vela-topo"><span class="vv-estrela">✦</span><span class="vv-selo">Vela Virtual</span></div>
        <img class="vv-vela-img" src="<?php echo esc_url(vv_gif_vela($dias)); ?>" alt="Vela acesa para <?php echo esc_attr(vv_nome_completo($vela->nome_para_quem)); ?>" loading="lazy">
        <div class="vv-para">Vela para</div>
        <div class="vv-nome"><?php echo esc_html(vv_nome_completo($vela->nome_para_quem)); ?></div>
        <div class="vv-de">acendida por <?php echo esc_html(vv_nome_completo($vela->nome_quem_pede)); ?></div>
        <?php if (!empty($vela->cidade)) : ?>
            <div class="vv-cidade"><?php echo esc_html($vela->cidade . ($vela->estado ? '/' . $vela->estado : '')); ?></div>
        <?php endif; ?>
        <div class="vv-faixa-dias">▦ <?php echo esc_html(vv_texto_dias($dias)); ?></div>
        <div class="vv-intencao">“<?php echo esc_html($vela->intencao); ?>”</div>
        <div class="vv-vela-rodape">
            <button type="button" class="vv-rezar" data-vv-rezar="<?php echo esc_attr($vela->id); ?>">† Rezar (<span><?php echo esc_html($vela->rezas); ?></span>)</button>
            <button type="button" class="vv-ler" data-vv-detalhe="<?php echo esc_attr($vela->token); ?>">Ler intenção →</button>
        </div>
    </article>
    <?php
    return ob_get_clean();
}

function vv_render_detalhe($vela) {
    $dias = vv_dias_restantes($vela);
    $link = vv_link_vela($vela->token);
    $texto_share = 'Acendi uma vela virtual para ' . vv_nome_completo($vela->nome_para_quem) . '. Veja e reze comigo: ' . $link;
    ob_start();
    ?>
    <img class="vv-vela-img vv-vela-popup" src="<?php echo esc_url(vv_gif_vela(max(1, $dias))); ?>" alt="Vela acesa">
    <div class="vv-centro"><span class="vv-selo">Vela Virtual</span></div>
    <h3 class="vv-popup-titulo">Vela para <?php echo esc_html(vv_nome_completo($vela->nome_para_quem)); ?></h3>
    <div class="vv-centro vv-popup-de">acendida por <strong><?php echo esc_html(vv_nome_completo($vela->nome_quem_pede)); ?></strong></div>
    <?php if (!empty($vela->cidade)) : ?>
        <div class="vv-centro vv-cidade"><?php echo esc_html($vela->cidade . ($vela->estado ? '/' . $vela->estado : '')); ?></div>
    <?php endif; ?>
    <div class="vv-faixa-dias vv-faixa-popup">▦ <?php echo esc_html(vv_texto_dias($dias)); ?></div>
    <p class="vv-intencao-completa">“<?php echo esc_html($vela->intencao); ?>”</p>
    <div class="vv-compartilhar">
        <a class="vv-share vv-share-wa" href="https://wa.me/?text=<?php echo rawurlencode($texto_share); ?>" target="_blank" rel="noopener">Compartilhar no WhatsApp</a>
        <a class="vv-share vv-share-fb" href="https://www.facebook.com/sharer/sharer.php?u=<?php echo rawurlencode($link); ?>" target="_blank" rel="noopener">Facebook</a>
        <button type="button" class="vv-share" data-vv-copiar="<?php echo esc_attr($link); ?>">Copiar link</button>
    </div>
    <div class="vv-popup-rodape">
        <button type="button" class="vv-rezar" data-vv-rezar="<?php echo esc_attr($vela->id); ?>">† Rezar (<span><?php echo esc_html($vela->rezas); ?></span>)</button>
        <button type="button" class="vv-btn vv-btn-navy vv-btn-fechar" data-vv-fechar>Fechar</button>
    </div>
    <?php
    return ob_get_clean();
}

function vv_render_popup_form() {
    $op = vv_opcoes();
    ob_start();
    ?>
    <div class="vv-overlay" id="vv-overlay-form" hidden>
        <div class="vv-modal" role="dialog" aria-modal="true" aria-label="Acender uma vela">
            <button type="button" class="vv-x" data-vv-fechar aria-label="Fechar janela">&times;</button>
            <img class="vv-vela-img vv-vela-popup" src="<?php echo esc_url(vv_gif_vela($op['dias'])); ?>" alt="Vela acesa">
            <h3 class="vv-popup-titulo">Acender uma vela</h3>
            <p class="vv-centro vv-popup-intro">Conte sua intenção e acenda a vela por quem você ama.</p>
            <div class="vv-erro" id="vv-form-erro" hidden></div>
            <div class="vv-campo">
                <label for="vv-f-quem">Seu nome *</label>
                <input type="text" id="vv-f-quem" class="vv-input" maxlength="120" placeholder="Quem está acendendo a vela" autocomplete="name">
            </div>
            <div class="vv-campo">
                <label for="vv-f-para">Nome de quem recebe a vela *</label>
                <input type="text" id="vv-f-para" class="vv-input" maxlength="120" placeholder="Para quem a vela será acesa">
            </div>
            <div class="vv-campo">
                <label for="vv-f-intencao">Sua intenção *</label>
                <textarea id="vv-f-intencao" maxlength="500" placeholder="Escreva, com suas palavras, a intenção desta vela."></textarea>
                <div class="vv-contador-chars"><span id="vv-f-count">0</span>/500</div>
            </div>
            <div class="vv-campo-duplo">
                <div class="vv-campo vv-campo-estado">
                    <label for="vv-f-estado">Estado *</label>
                    <select id="vv-f-estado" class="vv-input" autocomplete="address-level1">
                        <option value="">Selecione</option>
                        <?php foreach (vv_estados() as $uf => $rotulo) : ?>
                            <option value="<?php echo esc_attr($uf); ?>"><?php echo esc_html($rotulo); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="vv-campo vv-campo-cidade">
                    <label for="vv-f-cidade">Cidade *</label>
                    <input type="text" id="vv-f-cidade" class="vv-input" maxlength="120" placeholder="Selecione o estado primeiro" autocomplete="off" autocapitalize="words" autocorrect="off" spellcheck="false" role="combobox" aria-expanded="false" aria-controls="vv-cidades-lista" aria-autocomplete="list" disabled>
                    <div class="vv-cidades-lista" id="vv-cidades-lista" role="listbox" hidden></div>
                </div>
            </div>
            <div class="vv-campo">
                <label for="vv-f-paroquia">Paróquia que frequenta</label>
                <input type="text" id="vv-f-paroquia" class="vv-input" maxlength="160" placeholder="Nome da sua paróquia (opcional)">
            </div>
            <div class="vv-campo">
                <label for="vv-f-email">Seu e-mail *</label>
                <input type="email" id="vv-f-email" class="vv-input" maxlength="190" placeholder="voce@exemplo.com" autocomplete="email">
                <small class="vv-ajuda">Enviamos para este e-mail o link da sua vela para você acompanhar e compartilhar.</small>
            </div>
            <div class="vv-campo">
                <label for="vv-f-whatsapp">Seu WhatsApp *</label>
                <input type="tel" id="vv-f-whatsapp" class="vv-input" maxlength="25" placeholder="(17) 99999-9999" autocomplete="tel">
                <small class="vv-ajuda">Você recebe no WhatsApp o card da sua vela acesa com o link para compartilhar.</small>
            </div>
            <label class="vv-check">
                <input type="checkbox" id="vv-f-mural" checked>
                <span>Mostrar minha vela no mural público <small>(aparece o nome completo de quem acende e de quem recebe)</small></span>
            </label>
            <label class="vv-check" id="vv-check-privacidade">
                <input type="checkbox" id="vv-f-privacidade">
                <span>Li e aceito a <a href="<?php echo esc_url(vv_url_privacidade()); ?>" target="_blank" rel="noopener">Política de Privacidade</a>. *</span>
            </label>
            <label class="vv-check" id="vv-check-lgpd">
                <input type="checkbox" id="vv-f-lgpd">
                <span>Concordo que <?php echo esc_html(vv_nome_site()); ?> tem total direito sobre o uso das informações fornecidas e aceito o tratamento dos meus dados pessoais conforme a Lei Geral de Proteção de Dados (LGPD). *</span>
            </label>
            <input type="text" id="vv-f-site" class="vv-honeypot" tabindex="-1" autocomplete="off" aria-hidden="true">
            <button type="button" class="vv-btn vv-btn-enviar" id="vv-f-enviar">Acender minha vela</button>
            <div class="vv-nota">Sua vela fica acesa por <?php echo esc_html($op['dias']); ?> dias, diminuindo um pouco a cada dia.<br>Depois de acender, você recebe o card e o link para compartilhar.</div>
        </div>
    </div>
    <?php
    return ob_get_clean();
}

/* -------------------------------------------------------------------------
 * AJAX: acender vela
 * ---------------------------------------------------------------------- */
add_action('wp_ajax_vv_acender', 'vv_ajax_acender');
add_action('wp_ajax_nopriv_vv_acender', 'vv_ajax_acender');
function vv_ajax_acender() {
    check_ajax_referer('vela_virtual', 'nonce');

    // Honeypot anti-spam: campo invisível que só robô preenche.
    if (!empty($_POST['site'])) {
        wp_send_json_error(array('mensagem' => 'Não foi possível acender a vela.'), 400);
    }

    // Limite simples por IP: 5 velas por hora.
    $ip = vv_ip_visitante();
    $chave_limite = 'vv_limite_' . md5($ip);
    $tentativas = (int) get_transient($chave_limite);
    if ($tentativas >= 5) {
        wp_send_json_error(array('mensagem' => 'Você já acendeu várias velas. Aguarde um pouco e tente novamente.'), 429);
    }

    $quem = isset($_POST['quem']) ? sanitize_text_field(wp_unslash($_POST['quem'])) : '';
    $para = isset($_POST['para']) ? sanitize_text_field(wp_unslash($_POST['para'])) : '';
    $intencao = isset($_POST['intencao']) ? sanitize_textarea_field(wp_unslash($_POST['intencao'])) : '';
    $cidade = isset($_POST['cidade']) ? sanitize_text_field(wp_unslash($_POST['cidade'])) : '';
    $estado = isset($_POST['estado']) ? strtoupper(sanitize_text_field(wp_unslash($_POST['estado']))) : '';
    $paroquia = isset($_POST['paroquia']) ? sanitize_text_field(wp_unslash($_POST['paroquia'])) : '';
    $email = isset($_POST['email']) ? sanitize_email(wp_unslash($_POST['email'])) : '';
    $whatsapp = isset($_POST['whatsapp']) ? vv_normalizar_whatsapp(sanitize_text_field(wp_unslash($_POST['whatsapp']))) : '';
    $mural = !empty($_POST['mural']) ? 1 : 0;
    $aceite_privacidade = !empty($_POST['aceite_privacidade']) ? 1 : 0;
    $aceite_lgpd = !empty($_POST['aceite_lgpd']) ? 1 : 0;

    if (mb_strlen($quem) < 2) {
        wp_send_json_error(array('mensagem' => 'Informe o seu nome.'), 400);
    }
    if (mb_strlen($para) < 2) {
        wp_send_json_error(array('mensagem' => 'Informe o nome de quem recebe a vela.'), 400);
    }
    if (mb_strlen($intencao) < 3) {
        wp_send_json_error(array('mensagem' => 'Escreva a sua intenção.'), 400);
    }
    if (mb_strlen($cidade) < 2) {
        wp_send_json_error(array('mensagem' => 'Informe a sua cidade.'), 400);
    }
    if (!array_key_exists($estado, vv_estados())) {
        wp_send_json_error(array('mensagem' => 'Selecione o seu estado.'), 400);
    }
    // Cidade precisa ser da lista oficial do estado (IBGE), gravada na grafia oficial.
    $lista_cidades = vv_cidades_estado($estado);
    if ($lista_cidades) {
        $canonica = null;
        $busca = remove_accents(mb_strtolower($cidade));
        foreach ($lista_cidades as $nome_cidade) {
            if (remove_accents(mb_strtolower($nome_cidade)) === $busca) {
                $canonica = $nome_cidade;
                break;
            }
        }
        if ($canonica === null) {
            wp_send_json_error(array('mensagem' => 'Selecione a cidade na lista do estado escolhido.'), 400);
        }
        $cidade = $canonica;
    }
    if (!is_email($email)) {
        wp_send_json_error(array('mensagem' => 'Informe um e-mail válido.'), 400);
    }
    if (strlen($whatsapp) < 12 || strlen($whatsapp) > 13) {
        wp_send_json_error(array('mensagem' => 'Informe um WhatsApp válido com DDD.'), 400);
    }
    if (!$aceite_privacidade) {
        wp_send_json_error(array('mensagem' => 'É preciso aceitar a Política de Privacidade.'), 400);
    }
    if (!$aceite_lgpd) {
        wp_send_json_error(array('mensagem' => 'É preciso aceitar o uso das informações e a LGPD.'), 400);
    }

    $op = vv_opcoes();
    $agora = current_time('mysql');
    $expira = date('Y-m-d H:i:s', current_time('timestamp') + (int) $op['dias'] * DAY_IN_SECONDS);
    $token = wp_generate_password(16, false, false);

    global $wpdb;
    $ok = $wpdb->insert(vv_tabela(), array(
        'token'              => $token,
        'nome_quem_pede'     => mb_substr($quem, 0, 120),
        'nome_para_quem'     => mb_substr($para, 0, 120),
        'intencao'           => mb_substr($intencao, 0, 500),
        'cidade'             => mb_substr($cidade, 0, 120),
        'estado'             => $estado,
        'paroquia'           => mb_substr($paroquia, 0, 160),
        'email'              => $email,
        'whatsapp'           => $whatsapp,
        'mostrar_mural'      => $mural,
        'aprovado'           => $op['exigir_aprovacao'] ? 0 : 1,
        'rezas'              => 0,
        'aceite_privacidade' => $aceite_privacidade,
        'aceite_lgpd'        => $aceite_lgpd,
        'aceite_ip'          => $ip,
        'aceite_em'          => $agora,
        'criado_em'          => $agora,
        'expira_em'          => $expira,
    ));
    if (!$ok) {
        wp_send_json_error(array('mensagem' => 'Não foi possível acender a vela agora. Tente novamente.'), 500);
    }
    set_transient($chave_limite, $tentativas + 1, HOUR_IN_SECONDS);

    $vela = vv_buscar_vela_token($token);

    // Card da vela (imagem para compartilhar / WhatsApp / e-mail).
    $card_url = vv_gerar_card($vela);

    // E-mail com o link da vela.
    vv_enviar_email($vela, $card_url);

    // WhatsApp via API configurada (card + links).
    vv_enviar_whatsapp($vela, $card_url);

    /**
     * Disparado depois que uma vela é acesa.
     * Permite integrações externas (ex.: webhook do n8n).
     */
    do_action('vela_virtual_apos_acender', $vela, $card_url);

    wp_send_json_success(array(
        'mensagem' => $op['exigir_aprovacao']
            ? 'Sua vela foi acesa e aparecerá no mural após a aprovação.'
            : 'Sua vela foi acesa!',
        'detalhe'  => vv_render_detalhe($vela),
        'mural'    => vv_render_mural(1, ''),
        'total'    => vv_total_acesas(),
    ));
}

/* -------------------------------------------------------------------------
 * AJAX: rezar, mural (busca/paginação) e detalhe (popup)
 * ---------------------------------------------------------------------- */
add_action('wp_ajax_vv_rezar', 'vv_ajax_rezar');
add_action('wp_ajax_nopriv_vv_rezar', 'vv_ajax_rezar');
function vv_ajax_rezar() {
    check_ajax_referer('vela_virtual', 'nonce');
    $id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
    if ($id <= 0) {
        wp_send_json_error(array('mensagem' => 'Vela não encontrada.'), 400);
    }
    global $wpdb;
    $wpdb->query($wpdb->prepare('UPDATE ' . vv_tabela() . ' SET rezas = rezas + 1 WHERE id = %d', $id));
    $rezas = (int) $wpdb->get_var($wpdb->prepare('SELECT rezas FROM ' . vv_tabela() . ' WHERE id = %d', $id));
    wp_send_json_success(array('id' => $id, 'rezas' => $rezas));
}

add_action('wp_ajax_vv_mural', 'vv_ajax_mural');
add_action('wp_ajax_nopriv_vv_mural', 'vv_ajax_mural');
function vv_ajax_mural() {
    check_ajax_referer('vela_virtual', 'nonce');
    $pagina = isset($_POST['pagina']) ? (int) $_POST['pagina'] : 1;
    $busca = isset($_POST['busca']) ? sanitize_text_field(wp_unslash($_POST['busca'])) : '';
    wp_send_json_success(array(
        'mural' => vv_render_mural($pagina, $busca),
        'total' => vv_total_acesas(),
    ));
}

add_action('wp_ajax_vv_detalhe', 'vv_ajax_detalhe');
add_action('wp_ajax_nopriv_vv_detalhe', 'vv_ajax_detalhe');
function vv_ajax_detalhe() {
    check_ajax_referer('vela_virtual', 'nonce');
    $token = isset($_POST['token']) ? sanitize_text_field(wp_unslash($_POST['token'])) : '';
    $vela = vv_buscar_vela_token($token);
    if (!$vela) {
        wp_send_json_error(array('mensagem' => 'Vela não encontrada.'), 404);
    }
    wp_send_json_success(array('detalhe' => vv_render_detalhe($vela)));
}

/* -------------------------------------------------------------------------
 * Card da vela (imagem 1200x630 gerada com GD)
 * ---------------------------------------------------------------------- */
function vv_card_path_url($token) {
    $uploads = wp_upload_dir();
    $dir = $uploads['basedir'] . '/vela-virtual';
    $url = $uploads['baseurl'] . '/vela-virtual';
    return array($dir . '/' . $token . '-v3.png', $url . '/' . $token . '-v3.png', $dir);
}

function vv_gerar_card($vela) {
    list($path, $url, $dir) = vv_card_path_url($vela->token);
    if (file_exists($path)) {
        return $url;
    }
    if (!function_exists('imagecreatetruecolor')) {
        return VV_URL . 'assets/img/vela.png';
    }
    if (!file_exists($dir)) {
        wp_mkdir_p($dir);
    }

    $op = vv_opcoes();
    $img = imagecreatetruecolor(1200, 630);
    $creme = imagecolorallocate($img, 253, 251, 243);
    $marinho = imagecolorallocate($img, 27, 47, 90);
    $dourado = imagecolorallocate($img, 184, 134, 11);
    $cinza = imagecolorallocate($img, 85, 85, 85);
    $bege = imagecolorallocate($img, 232, 224, 200);
    imagefill($img, 0, 0, $creme);
    imagerectangle($img, 0, 0, 1199, 14, $marinho);
    imagerectangle($img, 24, 38, 1175, 605, $bege);

    // Vela à esquerda
    $vela_png = VV_DIR . 'assets/img/vela.png';
    if (file_exists($vela_png)) {
        $src = imagecreatefrompng($vela_png);
        if ($src) {
            imagealphablending($img, true);
            imagecopyresampled($img, $src, 70, 90, 0, 0, 330, 440, imagesx($src), imagesy($src));
            imagedestroy($src);
        }
    }

    $fonte_bold = VV_DIR . 'assets/fonts/DejaVuSans-Bold.ttf';
    $fonte = VV_DIR . 'assets/fonts/DejaVuSans.ttf';
    $x = 450;

    imagettftext($img, 24, 0, $x, 130, $dourado, $fonte_bold, 'V E L A   V I R T U A L');
    $titulo = 'Vela para ' . vv_nome_completo($vela->nome_para_quem);
    $tam_titulo = vv_tamanho_que_cabe($titulo, $fonte_bold, 52, 34, 1200 - $x - 50);
    imagettftext($img, $tam_titulo, 0, $x, 205, $marinho, $fonte_bold, $titulo);
    imagettftext($img, 28, 0, $x, 255, $cinza, $fonte, 'acendida por ' . vv_nome_completo($vela->nome_quem_pede));

    $intencao = '“' . $vela->intencao . '”';
    $linhas = vv_quebrar_texto($intencao, $fonte, 27, 660);
    $y = 330;
    foreach (array_slice($linhas, 0, 4) as $linha) {
        imagettftext($img, 27, 0, $x, $y, $marinho, $fonte, $linha);
        $y += 40;
    }

    $rodape = vv_nome_site() . ' · acesa por ' . (int) $op['dias'] . ' dias';
    $tam_rodape = vv_tamanho_que_cabe($rodape, $fonte, 22, 15, 1200 - $x - 50);
    if ($tam_rodape > 15 || vv_largura_texto($rodape, $fonte, 15) <= 1200 - $x - 50) {
        imagettftext($img, $tam_rodape, 0, $x, 560, $cinza, $fonte, $rodape);
    } else {
        // Nome do site muito longo: quebra em duas linhas para não cortar.
        $linhas_rodape = vv_quebrar_texto($rodape, $fonte, 20, 1200 - $x - 50);
        $y_rodape = 535;
        foreach (array_slice($linhas_rodape, 0, 2) as $linha_rodape) {
            imagettftext($img, 20, 0, $x, $y_rodape, $cinza, $fonte, $linha_rodape);
            $y_rodape += 28;
        }
    }

    imagepng($img, $path);
    imagedestroy($img);
    return file_exists($path) ? $url : VV_URL . 'assets/img/vela.png';
}

function vv_largura_texto($texto, $fonte, $tamanho) {
    $caixa = imagettfbbox($tamanho, 0, $fonte, $texto);
    return $caixa[2] - $caixa[0];
}

/* Maior tamanho de fonte (entre min e max) em que o texto cabe na largura */
function vv_tamanho_que_cabe($texto, $fonte, $max, $min, $largura_max) {
    for ($t = $max; $t > $min; $t--) {
        if (vv_largura_texto($texto, $fonte, $t) <= $largura_max) {
            return $t;
        }
    }
    return $min;
}

function vv_quebrar_texto($texto, $fonte, $tamanho, $largura_max) {
    $palavras = explode(' ', $texto);
    $linhas = array();
    $atual = '';
    foreach ($palavras as $palavra) {
        $teste = $atual === '' ? $palavra : $atual . ' ' . $palavra;
        $caixa = imagettfbbox($tamanho, 0, $fonte, $teste);
        if (($caixa[2] - $caixa[0]) > $largura_max && $atual !== '') {
            $linhas[] = $atual;
            $atual = $palavra;
        } else {
            $atual = $teste;
        }
    }
    if ($atual !== '') {
        $linhas[] = $atual;
    }
    return $linhas;
}

/* -------------------------------------------------------------------------
 * E-mail para quem acendeu
 * ---------------------------------------------------------------------- */
function vv_enviar_email($vela, $card_url) {
    if (!is_email($vela->email)) {
        return;
    }
    $op = vv_opcoes();
    $link = vv_link_vela($vela->token);
    $nome = vv_nome_completo($vela->nome_quem_pede);
    $para = vv_nome_completo($vela->nome_para_quem);

    $assunto = 'Sua vela virtual foi acesa';
    $corpo = '<div style="font-family:Arial,Helvetica,sans-serif;max-width:600px;margin:0 auto;color:#333;">'
        . '<p>Olá, ' . esc_html($nome) . '!</p>'
        . '<p>Sua vela virtual para <strong>' . esc_html($para) . '</strong> foi acesa e ficará acesa por '
        . esc_html($op['dias']) . ' dias, diminuindo um pouco a cada dia.</p>'
        . '<p style="text-align:center;"><img src="' . esc_url($card_url) . '" alt="Card da sua vela" style="max-width:100%;border-radius:12px;"></p>'
        . '<p style="text-align:center;"><a href="' . esc_url($link) . '" style="display:inline-block;background:#1B2F5A;color:#fff;'
        . 'text-decoration:none;font-weight:bold;padding:13px 30px;border-radius:999px;">Ver e compartilhar minha vela</a></p>'
        . '<p style="color:#555;">Intenção: “' . esc_html($vela->intencao) . '”</p>'
        . '<p style="color:#888;font-size:13px;">' . esc_html(vv_nome_site()) . '</p>'
        . '</div>';

    $headers = array('Content-Type: text/html; charset=UTF-8');
    if ($op['email_remetente'] !== '' && is_email($op['email_remetente'])) {
        $nome_remetente = $op['email_remetente_nome'] !== '' ? $op['email_remetente_nome'] : vv_nome_site();
        $headers[] = 'From: ' . $nome_remetente . ' <' . $op['email_remetente'] . '>';
    }
    wp_mail($vela->email, $assunto, $corpo, $headers);
}

/* -------------------------------------------------------------------------
 * WhatsApp via API (card + links) — URL e token nas configurações
 * ---------------------------------------------------------------------- */
function vv_enviar_whatsapp($vela, $card_url) {
    $op = vv_opcoes();
    if (!$op['whatsapp_ativo'] || $op['whatsapp_url'] === '') {
        return;
    }
    $link = vv_link_vela($vela->token);
    $mensagem = str_replace(
        array('{nome}', '{para}', '{intencao}', '{link}', '{dias}', '{site}'),
        array(
            vv_nome_completo($vela->nome_quem_pede),
            vv_nome_completo($vela->nome_para_quem),
            $vela->intencao,
            $link,
            (int) $op['dias'],
            vv_nome_site(),
        ),
        $op['whatsapp_modelo']
    );

    $payload = array(
        'number'      => $vela->whatsapp,
        'contactName' => $vela->nome_quem_pede,
        'body'        => $mensagem,
        'mediaType'   => 'image',
        'mediaPath'   => $card_url,
        'linkPreview' => true,
    );
    // Opcional: registrar a mensagem num ticket do CRM (número da fila).
    if ($op['whatsapp_fila'] !== '' && is_numeric($op['whatsapp_fila'])) {
        $payload['saveOnTicket'] = (int) $op['whatsapp_fila'];
    }
    /**
     * Permite adaptar o payload ao formato exato da API de WhatsApp usada.
     */
    $payload = apply_filters('vela_virtual_whatsapp_payload', $payload, $vela, $card_url);

    $headers = array('Content-Type' => 'application/json');
    if ($op['whatsapp_token'] !== '') {
        $headers['Authorization'] = 'Bearer ' . $op['whatsapp_token'];
    }

    $resposta = wp_remote_post($op['whatsapp_url'], array(
        'timeout' => 15,
        'headers' => $headers,
        'body'    => wp_json_encode($payload),
    ));

    if (is_wp_error($resposta)) {
        $resultado = 'Erro: ' . $resposta->get_error_message();
    } else {
        $codigo = wp_remote_retrieve_response_code($resposta);
        $corpo = substr(wp_remote_retrieve_body($resposta), 0, 300);
        $resultado = 'HTTP ' . $codigo . ' — ' . $corpo;
    }
    update_option('vela_virtual_ultimo_whatsapp', array(
        'quando'    => current_time('mysql'),
        'numero'    => $vela->whatsapp,
        'resultado' => $resultado,
    ), false);
}

/* -------------------------------------------------------------------------
 * Compartilhamento: Open Graph do link da vela (?vela=TOKEN)
 * ---------------------------------------------------------------------- */
add_action('wp_head', 'vv_open_graph', 5);
function vv_open_graph() {
    if (empty($_GET['vela'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        return;
    }
    $vela = vv_buscar_vela_token(sanitize_text_field(wp_unslash($_GET['vela']))); // phpcs:ignore
    if (!$vela) {
        return;
    }
    $titulo = 'Vela para ' . vv_nome_completo($vela->nome_para_quem) . ' — ' . vv_nome_site();
    $descricao = '“' . $vela->intencao . '” · ' . vv_texto_dias(vv_dias_restantes($vela)) . '. Reze comigo.';
    $imagem = vv_gerar_card($vela);
    $link = vv_link_vela($vela->token);

    if (defined('WPSEO_VERSION')) {
        // Yoast ativo: sobrescreve as tags dele para não duplicar.
        add_filter('wpseo_opengraph_title', function () use ($titulo) { return $titulo; });
        add_filter('wpseo_opengraph_desc', function () use ($descricao) { return $descricao; });
        add_filter('wpseo_opengraph_image', function () use ($imagem) { return $imagem; });
        add_filter('wpseo_twitter_title', function () use ($titulo) { return $titulo; });
        add_filter('wpseo_twitter_description', function () use ($descricao) { return $descricao; });
        add_filter('wpseo_twitter_image', function () use ($imagem) { return $imagem; });
        return;
    }

    echo '<meta property="og:type" content="website">' . "\n";
    echo '<meta property="og:title" content="' . esc_attr($titulo) . '">' . "\n";
    echo '<meta property="og:description" content="' . esc_attr($descricao) . '">' . "\n";
    echo '<meta property="og:image" content="' . esc_url($imagem) . '">' . "\n";
    echo '<meta property="og:url" content="' . esc_url($link) . '">' . "\n";
    echo '<meta name="twitter:card" content="summary_large_image">' . "\n";
}

/* -------------------------------------------------------------------------
 * Admin: menu, lista de velas e configurações
 * ---------------------------------------------------------------------- */
add_action('admin_menu', 'vv_admin_menu');
function vv_admin_menu() {
    add_menu_page('Velas Virtuais', 'Velas Virtuais', 'manage_options', 'vela-virtual', 'vv_admin_lista', 'dashicons-heart', 26);
    add_submenu_page('vela-virtual', 'Velas acesas', 'Velas acesas', 'manage_options', 'vela-virtual', 'vv_admin_lista');
    add_submenu_page('vela-virtual', 'Configurações', 'Configurações', 'manage_options', 'vela-virtual-config', 'vv_admin_config');
}

add_action('admin_init', 'vv_admin_acoes');
function vv_admin_acoes() {
    if (!current_user_can('manage_options')) {
        return;
    }
    if (empty($_GET['vv_acao']) || empty($_GET['id'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        return;
    }
    check_admin_referer('vv_admin_acao');
    global $wpdb;
    $id = (int) $_GET['id']; // phpcs:ignore
    $acao = sanitize_key(wp_unslash($_GET['vv_acao'])); // phpcs:ignore
    $tabela = vv_tabela();

    if ($acao === 'excluir') {
        $vela = $wpdb->get_row($wpdb->prepare("SELECT token FROM $tabela WHERE id = %d", $id));
        if ($vela) {
            list($path) = vv_card_path_url($vela->token);
            if (file_exists($path)) {
                wp_delete_file($path);
            }
        }
        $wpdb->delete($tabela, array('id' => $id));
    } elseif ($acao === 'mural') {
        $atual = (int) $wpdb->get_var($wpdb->prepare("SELECT mostrar_mural FROM $tabela WHERE id = %d", $id));
        $wpdb->update($tabela, array('mostrar_mural' => $atual ? 0 : 1), array('id' => $id));
    } elseif ($acao === 'aprovar') {
        $wpdb->update($tabela, array('aprovado' => 1), array('id' => $id));
    }

    wp_safe_redirect(remove_query_arg(array('vv_acao', 'id', '_wpnonce')));
    exit;
}

/* -------------------------------------------------------------------------
 * Admin: relatório com filtros pelos campos do cadastro + exportação CSV
 * ---------------------------------------------------------------------- */
function vv_filtros_admin() {
    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- filtros de leitura do relatório
    return array(
        's'        => isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : '',
        'cidade'   => isset($_GET['cidade']) ? sanitize_text_field(wp_unslash($_GET['cidade'])) : '',
        'estado'   => isset($_GET['estado']) ? strtoupper(sanitize_text_field(wp_unslash($_GET['estado']))) : '',
        'paroquia' => isset($_GET['paroquia']) ? sanitize_text_field(wp_unslash($_GET['paroquia'])) : '',
        'status'   => isset($_GET['status']) ? sanitize_key(wp_unslash($_GET['status'])) : '',
        'mural'    => isset($_GET['mural']) ? sanitize_key(wp_unslash($_GET['mural'])) : '',
        'de'       => isset($_GET['de']) ? sanitize_text_field(wp_unslash($_GET['de'])) : '',
        'ate'      => isset($_GET['ate']) ? sanitize_text_field(wp_unslash($_GET['ate'])) : '',
    );
    // phpcs:enable
}

function vv_where_filtros($f) {
    global $wpdb;
    $where = '1=1';
    $params = array();
    if ($f['s'] !== '') {
        $like = '%' . $wpdb->esc_like($f['s']) . '%';
        $where .= ' AND (nome_para_quem LIKE %s OR nome_quem_pede LIKE %s OR email LIKE %s OR whatsapp LIKE %s OR intencao LIKE %s)';
        $params = array_merge($params, array($like, $like, $like, $like, $like));
    }
    if ($f['cidade'] !== '') {
        $where .= ' AND cidade = %s';
        $params[] = $f['cidade'];
    }
    if ($f['estado'] !== '' && array_key_exists($f['estado'], vv_estados())) {
        $where .= ' AND estado = %s';
        $params[] = $f['estado'];
    }
    if ($f['paroquia'] !== '') {
        $where .= ' AND paroquia = %s';
        $params[] = $f['paroquia'];
    }
    if ($f['status'] === 'acesas') {
        $where .= ' AND expira_em > %s';
        $params[] = current_time('mysql');
    }
    if ($f['status'] === 'apagadas') {
        $where .= ' AND expira_em <= %s';
        $params[] = current_time('mysql');
    }
    if ($f['mural'] === 'sim') {
        $where .= ' AND mostrar_mural = 1 AND aprovado = 1';
    }
    if ($f['mural'] === 'nao') {
        $where .= ' AND (mostrar_mural = 0 OR aprovado = 0)';
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $f['de'])) {
        $where .= ' AND criado_em >= %s';
        $params[] = $f['de'] . ' 00:00:00';
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $f['ate'])) {
        $where .= ' AND criado_em <= %s';
        $params[] = $f['ate'] . ' 23:59:59';
    }
    return array($where, $params);
}

function vv_valores_distintos($coluna) {
    global $wpdb;
    if (!in_array($coluna, array('cidade', 'paroquia'), true)) {
        return array();
    }
    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- coluna validada acima
    return $wpdb->get_results("SELECT $coluna AS valor, COUNT(*) AS total FROM " . vv_tabela() . " WHERE $coluna <> '' GROUP BY $coluna ORDER BY total DESC, valor ASC LIMIT 200");
}

function vv_admin_lista() {
    global $wpdb;
    $tabela = vv_tabela();
    $f = vv_filtros_admin();
    list($where, $params) = vv_where_filtros($f);
    $pagina = isset($_GET['paged']) ? max(1, (int) $_GET['paged']) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    $por_pagina = 20;
    $offset = ($pagina - 1) * $por_pagina;

    $total = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $tabela WHERE $where", $params));
    $paginas = max(1, (int) ceil($total / $por_pagina));
    $velas = $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM $tabela WHERE $where ORDER BY criado_em DESC LIMIT %d OFFSET %d",
        array_merge($params, array($por_pagina, $offset))
    ));

    // Resumo do relatório (sobre o filtro atual)
    $agora = current_time('mysql');
    $acesas_filtro = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM $tabela WHERE $where AND expira_em > %s",
        array_merge($params, array($agora))
    ));
    $rezas_filtro = (int) $wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(rezas),0) FROM $tabela WHERE $where", $params));
    $top_paroquias = $wpdb->get_results($wpdb->prepare(
        "SELECT paroquia AS valor, COUNT(*) AS total FROM $tabela WHERE $where AND paroquia <> '' GROUP BY paroquia ORDER BY total DESC LIMIT 5",
        $params
    ));
    $top_cidades = $wpdb->get_results($wpdb->prepare(
        "SELECT CONCAT(cidade, '/', estado) AS valor, COUNT(*) AS total FROM $tabela WHERE $where AND cidade <> '' GROUP BY cidade, estado ORDER BY total DESC LIMIT 5",
        $params
    ));

    $cidades = vv_valores_distintos('cidade');
    $paroquias = vv_valores_distintos('paroquia');
    $tem_filtro = implode('', $f) !== '';
    $url_csv = wp_nonce_url(
        add_query_arg(array_merge(array('action' => 'vv_exportar_csv'), array_filter($f)), admin_url('admin-post.php')),
        'vv_exportar_csv'
    );
    ?>
    <div class="wrap">
        <h1>Velas Virtuais — Relatório</h1>
        <p><strong><?php echo esc_html(number_format_i18n(vv_total_acesas())); ?></strong> velas públicas acesas agora no mural.
        Use o shortcode <code>[vela_virtual]</code> na página das velas.</p>

        <form method="get" style="background:#fff;border:1px solid #ccd0d4;padding:14px 16px;margin:14px 0;">
            <input type="hidden" name="page" value="vela-virtual">
            <div style="display:flex;flex-wrap:wrap;gap:12px;align-items:flex-end;">
                <label>Buscar<br>
                    <input type="search" name="s" value="<?php echo esc_attr($f['s']); ?>" placeholder="Nome, e-mail, WhatsApp ou intenção" style="width:240px;">
                </label>
                <label>Cidade<br>
                    <select name="cidade">
                        <option value="">Todas</option>
                        <?php foreach ($cidades as $c) : ?>
                            <option value="<?php echo esc_attr($c->valor); ?>" <?php selected($f['cidade'], $c->valor); ?>><?php echo esc_html($c->valor . ' (' . $c->total . ')'); ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Estado<br>
                    <select name="estado">
                        <option value="">Todos</option>
                        <?php foreach (vv_estados() as $uf => $rotulo) : ?>
                            <option value="<?php echo esc_attr($uf); ?>" <?php selected($f['estado'], $uf); ?>><?php echo esc_html($rotulo); ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Paróquia<br>
                    <select name="paroquia">
                        <option value="">Todas</option>
                        <?php foreach ($paroquias as $p) : ?>
                            <option value="<?php echo esc_attr($p->valor); ?>" <?php selected($f['paroquia'], $p->valor); ?>><?php echo esc_html($p->valor . ' (' . $p->total . ')'); ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Status<br>
                    <select name="status">
                        <option value="">Todas</option>
                        <option value="acesas" <?php selected($f['status'], 'acesas'); ?>>Acesas</option>
                        <option value="apagadas" <?php selected($f['status'], 'apagadas'); ?>>Apagadas</option>
                    </select>
                </label>
                <label>Mural<br>
                    <select name="mural">
                        <option value="">Todas</option>
                        <option value="sim" <?php selected($f['mural'], 'sim'); ?>>No mural</option>
                        <option value="nao" <?php selected($f['mural'], 'nao'); ?>>Fora do mural</option>
                    </select>
                </label>
                <label>De<br>
                    <input type="date" name="de" value="<?php echo esc_attr($f['de']); ?>">
                </label>
                <label>Até<br>
                    <input type="date" name="ate" value="<?php echo esc_attr($f['ate']); ?>">
                </label>
                <span>
                    <button class="button button-primary">Filtrar</button>
                    <?php if ($tem_filtro) : ?>
                        <a class="button" href="<?php echo esc_url(admin_url('admin.php?page=vela-virtual')); ?>">Limpar filtros</a>
                    <?php endif; ?>
                    <a class="button" href="<?php echo esc_url($url_csv); ?>">Exportar CSV (Excel)</a>
                </span>
            </div>
        </form>

        <div style="background:#FDFBF3;border:1px solid #E8E0C8;border-radius:8px;padding:12px 16px;margin:0 0 14px;">
            <strong>Resumo<?php echo $tem_filtro ? ' do filtro' : ''; ?>:</strong>
            <?php echo esc_html(number_format_i18n($total)); ?> vela(s) encontrada(s) ·
            <?php echo esc_html(number_format_i18n($acesas_filtro)); ?> acesa(s) agora ·
            <?php echo esc_html(number_format_i18n($rezas_filtro)); ?> oração(ões) recebida(s)
            <?php if ($top_paroquias) : ?>
                <br><strong>Paróquias:</strong>
                <?php echo esc_html(implode(' · ', array_map(function ($p) { return $p->valor . ' (' . $p->total . ')'; }, $top_paroquias))); ?>
            <?php endif; ?>
            <?php if ($top_cidades) : ?>
                <br><strong>Cidades:</strong>
                <?php echo esc_html(implode(' · ', array_map(function ($c) { return $c->valor . ' (' . $c->total . ')'; }, $top_cidades))); ?>
            <?php endif; ?>
        </div>

        <table class="widefat striped">
            <thead>
                <tr>
                    <th>Vela para</th><th>Acendida por</th><th>Intenção</th><th>Cidade/UF</th><th>Paróquia</th>
                    <th>Contato</th><th>Rezas</th><th>Status</th><th>Aceites</th><th>Data</th><th>Ações</th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$velas) : ?>
                <tr><td colspan="11">Nenhuma vela encontrada para esse filtro.</td></tr>
            <?php endif; ?>
            <?php foreach ($velas as $vela) : ?>
                <?php $dias = vv_dias_restantes($vela); ?>
                <tr>
                    <td><strong><?php echo esc_html($vela->nome_para_quem); ?></strong></td>
                    <td><?php echo esc_html($vela->nome_quem_pede); ?></td>
                    <td><?php echo esc_html(mb_strimwidth($vela->intencao, 0, 90, '…')); ?></td>
                    <td><?php echo esc_html($vela->cidade !== '' ? $vela->cidade . '/' . $vela->estado : '—'); ?></td>
                    <td><?php echo esc_html($vela->paroquia !== '' ? $vela->paroquia : '—'); ?></td>
                    <td><?php echo esc_html($vela->email); ?><br><?php echo esc_html($vela->whatsapp); ?></td>
                    <td><?php echo esc_html($vela->rezas); ?></td>
                    <td><?php echo $dias > 0 ? 'Acesa — ' . esc_html(vv_texto_dias($dias)) : 'Apagada'; ?>
                        <br><small><?php echo $vela->mostrar_mural && $vela->aprovado ? 'No mural' : 'Fora do mural'; ?></small>
                        <?php echo $vela->aprovado ? '' : '<br><strong>Aguardando aprovação</strong>'; ?></td>
                    <td><?php echo ($vela->aceite_privacidade && $vela->aceite_lgpd) ? 'Privacidade + LGPD' : '—'; ?><br><small><?php echo esc_html($vela->aceite_ip); ?></small></td>
                    <td><?php echo esc_html(date_i18n('d/m/Y H:i', strtotime($vela->criado_em))); ?></td>
                    <td style="white-space:nowrap;">
                        <a href="<?php echo esc_url(vv_link_vela($vela->token)); ?>" target="_blank" rel="noopener">Ver</a> ·
                        <?php if (!$vela->aprovado) : ?>
                            <a href="<?php echo esc_url(wp_nonce_url(add_query_arg(array('vv_acao' => 'aprovar', 'id' => $vela->id)), 'vv_admin_acao')); ?>">Aprovar</a> ·
                        <?php endif; ?>
                        <a href="<?php echo esc_url(wp_nonce_url(add_query_arg(array('vv_acao' => 'mural', 'id' => $vela->id)), 'vv_admin_acao')); ?>"><?php echo $vela->mostrar_mural ? 'Ocultar do mural' : 'Mostrar no mural'; ?></a> ·
                        <a href="<?php echo esc_url(wp_nonce_url(add_query_arg(array('vv_acao' => 'excluir', 'id' => $vela->id)), 'vv_admin_acao')); ?>" onclick="return confirm('Excluir esta vela definitivamente?');">Excluir</a>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php if ($paginas > 1) : ?>
            <p>
                <?php for ($p = 1; $p <= $paginas; $p++) : ?>
                    <?php if ($p === $pagina) : ?><strong><?php echo esc_html($p); ?></strong>
                    <?php else : ?><a href="<?php echo esc_url(add_query_arg(array_merge(array_filter($f), array('paged' => $p)))); ?>"><?php echo esc_html($p); ?></a>
                    <?php endif; ?>
                <?php endfor; ?>
            </p>
        <?php endif; ?>
    </div>
    <?php
}

add_action('admin_post_vv_exportar_csv', 'vv_exportar_csv');
function vv_exportar_csv() {
    if (!current_user_can('manage_options')) {
        wp_die('Sem permissão.');
    }
    check_admin_referer('vv_exportar_csv');
    global $wpdb;
    $f = vv_filtros_admin();
    list($where, $params) = vv_where_filtros($f);
    $velas = $wpdb->get_results($wpdb->prepare(
        'SELECT * FROM ' . vv_tabela() . " WHERE $where ORDER BY criado_em DESC",
        $params
    ));

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename=velas-virtuais-' . date('Y-m-d') . '.csv');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // BOM para o Excel reconhecer UTF-8
    fputcsv($out, array(
        'Data', 'Vela para', 'Acendida por', 'Intenção', 'Cidade', 'Estado', 'Paróquia',
        'E-mail', 'WhatsApp', 'Rezas', 'Status', 'Dias restantes', 'No mural', 'Aprovada',
        'Aceite privacidade', 'Aceite LGPD', 'IP do aceite', 'Link da vela',
    ), ';');
    foreach ($velas as $vela) {
        $dias = vv_dias_restantes($vela);
        fputcsv($out, array(
            date_i18n('d/m/Y H:i', strtotime($vela->criado_em)),
            $vela->nome_para_quem,
            $vela->nome_quem_pede,
            $vela->intencao,
            $vela->cidade,
            $vela->estado,
            $vela->paroquia,
            $vela->email,
            $vela->whatsapp,
            $vela->rezas,
            $dias > 0 ? 'Acesa' : 'Apagada',
            $dias,
            $vela->mostrar_mural ? 'Sim' : 'Não',
            $vela->aprovado ? 'Sim' : 'Não',
            $vela->aceite_privacidade ? 'Sim' : 'Não',
            $vela->aceite_lgpd ? 'Sim' : 'Não',
            $vela->aceite_ip,
            vv_link_vela($vela->token),
        ), ';');
    }
    fclose($out);
    exit;
}

add_action('admin_init', 'vv_registrar_config');
function vv_registrar_config() {
    register_setting('vela_virtual', 'vela_virtual_opcoes', 'vv_sanitizar_opcoes');
}

function vv_sanitizar_opcoes($entrada) {
    $atual = vv_opcoes();
    if (!is_array($entrada)) {
        return $atual;
    }
    $saida = $atual;
    $saida['dias'] = max(1, min(30, isset($entrada['dias']) ? (int) $entrada['dias'] : 7));
    $saida['por_pagina'] = max(1, min(60, isset($entrada['por_pagina']) ? (int) $entrada['por_pagina'] : 12));
    $saida['exigir_aprovacao'] = !empty($entrada['exigir_aprovacao']) ? 1 : 0;
    $saida['nome_site'] = isset($entrada['nome_site']) ? sanitize_text_field($entrada['nome_site']) : '';
    $saida['url_privacidade'] = isset($entrada['url_privacidade']) ? esc_url_raw($entrada['url_privacidade']) : '';
    $saida['url_pagina'] = isset($entrada['url_pagina']) ? esc_url_raw($entrada['url_pagina']) : '';
    $saida['texto_intro'] = isset($entrada['texto_intro']) ? sanitize_textarea_field($entrada['texto_intro']) : $atual['texto_intro'];
    $saida['email_remetente_nome'] = isset($entrada['email_remetente_nome']) ? sanitize_text_field($entrada['email_remetente_nome']) : '';
    $saida['email_remetente'] = isset($entrada['email_remetente']) ? sanitize_email($entrada['email_remetente']) : '';
    $saida['whatsapp_ativo'] = !empty($entrada['whatsapp_ativo']) ? 1 : 0;
    $saida['whatsapp_url'] = isset($entrada['whatsapp_url']) ? esc_url_raw($entrada['whatsapp_url']) : '';
    // Token: campo vazio mantém o token já salvo.
    if (isset($entrada['whatsapp_token']) && trim($entrada['whatsapp_token']) !== '') {
        $saida['whatsapp_token'] = sanitize_text_field($entrada['whatsapp_token']);
    }
    $saida['whatsapp_fila'] = isset($entrada['whatsapp_fila']) ? sanitize_text_field($entrada['whatsapp_fila']) : '';
    $saida['whatsapp_modelo'] = isset($entrada['whatsapp_modelo']) ? sanitize_textarea_field($entrada['whatsapp_modelo']) : $atual['whatsapp_modelo'];
    return $saida;
}

function vv_admin_config() {
    $op = vv_opcoes();
    $ultimo = get_option('vela_virtual_ultimo_whatsapp', null);
    ?>
    <div class="wrap">
        <h1>Vela Virtual — Configurações</h1>
        <p>Coloque o shortcode <code>[vela_virtual]</code> na página onde o mural de velas deve aparecer.</p>
        <form method="post" action="options.php">
            <?php settings_fields('vela_virtual'); ?>
            <h2 class="title">Geral</h2>
            <table class="form-table">
                <tr>
                    <th><label for="vv-dias">Dias acesa</label></th>
                    <td><input type="number" id="vv-dias" name="vela_virtual_opcoes[dias]" value="<?php echo esc_attr($op['dias']); ?>" min="1" max="30" class="small-text">
                    <p class="description">A vela diminui um pouco a cada dia até apagar. Os GIFs foram desenhados para 7 dias.</p></td>
                </tr>
                <tr>
                    <th><label for="vv-por-pagina">Velas por página</label></th>
                    <td><input type="number" id="vv-por-pagina" name="vela_virtual_opcoes[por_pagina]" value="<?php echo esc_attr($op['por_pagina']); ?>" min="1" max="60" class="small-text"></td>
                </tr>
                <tr>
                    <th>Moderação</th>
                    <td><label><input type="checkbox" name="vela_virtual_opcoes[exigir_aprovacao]" value="1" <?php checked($op['exigir_aprovacao']); ?>>
                    Exigir aprovação antes de a vela aparecer no mural</label></td>
                </tr>
                <tr>
                    <th><label for="vv-texto-intro">Texto de introdução</label></th>
                    <td><textarea id="vv-texto-intro" name="vela_virtual_opcoes[texto_intro]" rows="3" class="large-text"><?php echo esc_textarea($op['texto_intro']); ?></textarea></td>
                </tr>
                <tr>
                    <th><label for="vv-url-pagina">URL da página das velas</label></th>
                    <td><input type="url" id="vv-url-pagina" name="vela_virtual_opcoes[url_pagina]" value="<?php echo esc_attr($op['url_pagina']); ?>" class="regular-text" placeholder="<?php echo esc_attr(vv_url_pagina()); ?>">
                    <p class="description">Usada nos links de compartilhamento. Deixe vazio para detectar automaticamente pela página do shortcode.</p></td>
                </tr>
            </table>

            <h2 class="title">Privacidade e LGPD</h2>
            <table class="form-table">
                <tr>
                    <th><label for="vv-nome-site">Nome do site (texto da LGPD)</label></th>
                    <td><input type="text" id="vv-nome-site" name="vela_virtual_opcoes[nome_site]" value="<?php echo esc_attr($op['nome_site']); ?>" class="regular-text" placeholder="<?php echo esc_attr(get_bloginfo('name')); ?>">
                    <p class="description">Aparece no aceite: “Concordo que <em>nome do site</em> tem total direito sobre o uso das informações…”</p></td>
                </tr>
                <tr>
                    <th><label for="vv-url-privacidade">URL da Política de Privacidade</label></th>
                    <td><input type="url" id="vv-url-privacidade" name="vela_virtual_opcoes[url_privacidade]" value="<?php echo esc_attr($op['url_privacidade']); ?>" class="regular-text" placeholder="<?php echo esc_attr(vv_url_privacidade()); ?>"></td>
                </tr>
            </table>

            <h2 class="title">E-mail</h2>
            <table class="form-table">
                <tr>
                    <th><label for="vv-email-nome">Nome do remetente</label></th>
                    <td><input type="text" id="vv-email-nome" name="vela_virtual_opcoes[email_remetente_nome]" value="<?php echo esc_attr($op['email_remetente_nome']); ?>" class="regular-text" placeholder="<?php echo esc_attr(vv_nome_site()); ?>"></td>
                </tr>
                <tr>
                    <th><label for="vv-email">E-mail do remetente</label></th>
                    <td><input type="email" id="vv-email" name="vela_virtual_opcoes[email_remetente]" value="<?php echo esc_attr($op['email_remetente']); ?>" class="regular-text">
                    <p class="description">Deixe vazio para usar o remetente padrão do WordPress.</p></td>
                </tr>
            </table>

            <h2 class="title">WhatsApp (API do CRM Grupo Perussi)</h2>
            <div class="notice notice-warning inline" style="margin:12px 0;">
                <p><strong>Aviso:</strong> o envio por WhatsApp só funciona com a integração do CRM do Grupo Perussi.
                Entre em contato para saber mais e contratar a integração:
                <a href="https://grupoperussi.cloud" target="_blank" rel="noopener noreferrer">grupoperussi.cloud</a></p>
            </div>
            <p>Ao acender uma vela, o plugin envia um POST em JSON para o endpoint abaixo com
            <code>number</code> (WhatsApp de quem acendeu), <code>contactName</code>, <code>body</code> (mensagem),
            <code>mediaType: image</code> e <code>mediaPath</code> (card da vela), com <code>linkPreview</code> ligado.
            O token vai no cabeçalho <code>Authorization: Bearer</code>.</p>
            <table class="form-table">
                <tr>
                    <th>Envio por WhatsApp</th>
                    <td><label><input type="checkbox" name="vela_virtual_opcoes[whatsapp_ativo]" value="1" <?php checked($op['whatsapp_ativo']); ?>>
                    Enviar o card da vela para o WhatsApp de quem acendeu</label></td>
                </tr>
                <tr>
                    <th><label for="vv-wa-url">URL da API</label></th>
                    <td><input type="url" id="vv-wa-url" name="vela_virtual_opcoes[whatsapp_url]" value="<?php echo esc_attr($op['whatsapp_url']); ?>" class="regular-text" placeholder="https://..."></td>
                </tr>
                <tr>
                    <th><label for="vv-wa-token">Token da API</label></th>
                    <td><input type="password" id="vv-wa-token" name="vela_virtual_opcoes[whatsapp_token]" value="" class="regular-text" autocomplete="new-password"
                        placeholder="<?php echo $op['whatsapp_token'] !== '' ? '•••••••• (token salvo — preencha só para trocar)' : 'Cole o token aqui'; ?>"></td>
                </tr>
                <tr>
                    <th><label for="vv-wa-fila">Fila do ticket (opcional)</label></th>
                    <td><input type="number" id="vv-wa-fila" name="vela_virtual_opcoes[whatsapp_fila]" value="<?php echo esc_attr($op['whatsapp_fila']); ?>" class="small-text" min="1">
                    <p class="description">Se preencher com o número da fila, a mensagem fica registrada num ticket do CRM (<code>saveOnTicket</code>). Deixe vazio para só enviar a mensagem, sem criar ticket.</p></td>
                </tr>
                <tr>
                    <th><label for="vv-wa-modelo">Modelo da mensagem</label></th>
                    <td><textarea id="vv-wa-modelo" name="vela_virtual_opcoes[whatsapp_modelo]" rows="5" class="large-text"><?php echo esc_textarea($op['whatsapp_modelo']); ?></textarea>
                    <p class="description">Variáveis: <code>{nome}</code> <code>{para}</code> <code>{intencao}</code> <code>{link}</code> <code>{dias}</code> <code>{site}</code></p></td>
                </tr>
            </table>
            <?php if ($ultimo) : ?>
                <p><strong>Último envio de WhatsApp:</strong>
                <?php echo esc_html(date_i18n('d/m/Y H:i', strtotime($ultimo['quando']))); ?> para
                <?php echo esc_html($ultimo['numero']); ?> — <?php echo esc_html($ultimo['resultado']); ?></p>
            <?php endif; ?>
            <?php submit_button('Salvar configurações'); ?>
        </form>
    </div>
    <?php
}

<?php
/**
 * Plugin Name: PICKLOG Interactive Lab
 * Description: IPIP 기반 심리테스트, 정밀 만세력 사주·운세, 사주 궁합. 숏코드: [picklog_interactive], [picklog_interactive test="love"], [picklog_fortune], [picklog_compatibility], [picklog_ipip50]
 * Version: 2.7.6
 * Requires PHP: 7.4
 * Text Domain: picklog-interactive
 */
if (!defined('ABSPATH')) exit;
define('PICKLOG_LAB_FILE', __FILE__);
require_once __DIR__ . '/includes/settings.php';
require_once __DIR__ . '/includes/rest.php';
require_once __DIR__ . '/includes/updater.php';

final class Picklog_Interactive_Lab {
	const VERSION = '2.7.6';
	/** 애드센스 게시자 ID(사이트 head 광고 코드와 같은 값). ads.txt에 씀. */
	const ADS_PUB = 'pub-6450428460470087';
	const SHORTCODES = ['picklog_interactive', 'picklog_personality', 'picklog_ipip50', 'picklog_fortune', 'picklog_saju', 'picklog_compatibility', 'picklog_ttibti', 'picklog_today_tti', 'picklog_game'];
	const TESTS = ['saju', 'compat', 'type', 'bigfive', 'love', 'relation', 'work', 'money', 'stress', 'career', 'animal'];

	static function init() {
		add_shortcode('picklog_interactive', [__CLASS__, 'render']);
		add_shortcode('picklog_personality', [__CLASS__, 'personality']);
		add_shortcode('picklog_ipip50', [__CLASS__, 'personality']);
		add_shortcode('picklog_fortune', [__CLASS__, 'fortune']);
		add_shortcode('picklog_saju', [__CLASS__, 'fortune']);
		add_shortcode('picklog_compatibility', [__CLASS__, 'compatibility']);
		add_shortcode('picklog_latest', [__CLASS__, 'latest']);
		add_shortcode('picklog_ttibti', [__CLASS__, 'ttibti']);
		add_shortcode('picklog_hero', [__CLASS__, 'hero']);
		add_shortcode('picklog_today_tti', [__CLASS__, 'today_tti']);
		add_shortcode('picklog_game', [__CLASS__, 'game']);
		add_action('wp_enqueue_scripts', [__CLASS__, 'register']);
		add_filter('body_class', [__CLASS__, 'body_class']);
		add_action('astra_primary_content_top', [__CLASS__, 'category_hero'], 1);
		add_filter('comments_open', [__CLASS__, 'disable_comments'], 20, 2);
		add_filter('pings_open', [__CLASS__, 'disable_comments'], 20, 2);
		add_action('template_redirect', [__CLASS__, 'gone'], 1);
		add_action('template_redirect', [__CLASS__, 'author_archive'], 0);
		add_filter('wp_sitemaps_add_provider', [__CLASS__, 'no_user_sitemap'], 10, 2);
		add_action('init', [__CLASS__, 'ads_txt'], 0);
		add_filter('wp_robots', [__CLASS__, 'robots_thin']);
		add_action('template_redirect', [__CLASS__, 'feed_noindex'], 0);
		add_filter('wp_sitemaps_taxonomies', [__CLASS__, 'sitemap_taxonomies']);
		add_filter('wp_sitemaps_posts_query_args', [__CLASS__, 'sitemap_posts'], 10, 2);
		// 사이트에 Rank Math가 켜져 있음 → Rank Math가 robots 메타와 사이트맵을 직접 만들므로 같은 규칙을 Rank Math에도
		add_filter('rank_math/frontend/robots', [__CLASS__, 'rank_math_robots']);
		add_filter('rank_math/sitemap/exclude_taxonomy', [__CLASS__, 'rank_math_exclude_tax'], 10, 2);
		add_filter('rank_math/sitemap/entry', [__CLASS__, 'rank_math_entry'], 10, 3);
		Picklog_Lab_Settings::init();
		Picklog_Lab_REST::init();
		Picklog_Lab_Updater::init();
	}

	/**
	 * 2026-11-07: 예전 쇼핑 블로그 글(지금은 비공개)로 들어오면 404 대신 410(영구 삭제)을 보냄 → 구글이 빨리 지움.
	 * 사람에게는 사주·성격검사로 가는 안내를 보여 줌. 공개 글·페이지에는 영향 없음.
	 */
	/** 2026-11-07: 애드센스 화면 "Ads.txt 상태: 찾을 수 없음" → /ads.txt 를 플러그인이 직접 내보냄(파일 업로드 없이). */
	static function ads_txt() {
		$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
		if ($path !== '/ads.txt') return;
		$pub = preg_replace('/^ca-/', '', (string) (Picklog_Lab_Settings::get()['adsense_client'] ?? '')) ?: self::ADS_PUB;
		status_header(200);
		header('Content-Type: text/plain; charset=utf-8');
		header('Cache-Control: public, max-age=86400');
		echo 'google.com, ' . preg_replace('/[^a-z0-9\-]/', '', $pub) . ", DIRECT, f08c47fec0942fa0\n";
		exit;
	}

	/**
	 * 2026-11-19 서치콘솔 '크롤링됨 - 색인 안 됨' 39개 대부분이 태그 목록·피드(/tag/…/, /feed/)와 게임 페이지.
	 * 얇은 자동 목록은 검색에서 빼고(링크는 따라가게 follow 유지), 사이트맵에서도 뺌 → 구글이 글 페이지에 집중.
	 */
	const NOINDEX_PAGES = ['game'];

	static function robots_thin($robots) {
		if (self::is_thin()) {
			$robots['noindex'] = true;
			$robots['follow'] = true;
			unset($robots['max-image-preview']);
		}
		return $robots;
	}

	static function is_thin() {
		return is_tag() || is_search() || is_date() || is_author() || (is_archive() && is_paged()) || is_page(self::NOINDEX_PAGES);
	}

	static function rank_math_robots($robots) {
		if (!self::is_thin()) return $robots;
		$robots = is_array($robots) ? $robots : [];
		$robots['index'] = 'noindex';
		$robots['follow'] = 'follow';
		return $robots;
	}

	static function rank_math_exclude_tax($exclude, $taxonomy) {
		return $taxonomy === 'post_tag' ? true : $exclude;
	}

	static function rank_math_entry($url, $type, $object) {
		if ($type === 'post' && is_object($object) && ($object->post_type ?? '') === 'page' && in_array($object->post_name ?? '', self::NOINDEX_PAGES, true)) return false;
		return $url;
	}

	static function feed_noindex() {
		if (is_feed()) header('X-Robots-Tag: noindex, follow');
	}

	static function sitemap_taxonomies($taxonomies) {
		unset($taxonomies['post_tag']);
		return $taxonomies;
	}

	static function sitemap_posts($args, $post_type) {
		if ($post_type !== 'page') return $args;
		$ids = [];
		foreach (self::NOINDEX_PAGES as $slug) {
			$p = get_page_by_path($slug);
			if ($p) $ids[] = $p->ID;
		}
		if ($ids) $args['post__not_in'] = array_merge((array) ($args['post__not_in'] ?? []), $ids);
		return $args;
	}

	static function gone() {
		if (!is_404()) return;
		$path = trim(rawurldecode((string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH)), '/');
		if ($path === '' || strpos($path, '/') !== false) return;
		$p = get_page_by_path($path, OBJECT, 'post');
		if (!$p || $p->post_status === 'publish') return;
		status_header(410);
		nocache_headers();
		header('X-Robots-Tag: noindex');
		$home = esc_url(home_url('/'));
		echo '<!doctype html><html lang="ko"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">'
			. '<title>정리된 글 – ' . esc_html(get_bloginfo('name')) . '</title></head><body style="font-family:sans-serif;max-width:560px;margin:60px auto;padding:0 20px;line-height:1.6">'
			. '<h1 style="font-size:22px">이 글은 정리되었어요</h1><p>PICKLOG는 이제 사주·운세와 성격 심리 콘텐츠만 다뤄요.</p>'
			. '<p><a href="' . $home . 'big-five-test/">Big Five 성격검사</a> · <a href="' . $home . 'saju/">무료 사주 풀이</a> · <a href="' . $home . '">홈으로</a></p></body></html>';
		exit;
	}

	/** 2026-12-29: 작성자 글 목록(/author/…)은 1인 사이트라 홈과 같은 얇은 페이지 → 소개 페이지로 영구 이동, 사이트맵에서도 뺌. */
	static function author_archive() {
		if (!is_author()) return;
		wp_safe_redirect(home_url('/about/'), 301);
		exit;
	}
	static function no_user_sitemap($provider, $name) {
		return $name === 'users' ? false : $provider;
	}

	static function is_test_page($post_id = 0) {
		$post = $post_id ? get_post($post_id) : get_queried_object();
		if (!$post instanceof WP_Post) return false;
		if ($post->post_type !== 'post' && $post->post_type !== 'page') return false;
		foreach (self::SHORTCODES as $sc) if (has_shortcode($post->post_content, $sc)) return true;
		return false;
	}
	static function body_class($classes) {
		if (is_singular() && self::is_test_page()) $classes[] = 'picklog-test-page';
		if (self::category_key()) $classes[] = 'picklog-cat-hero';
		return $classes;
	}
	/** 글 목록(카테고리) 페이지 히어로 키: 정해 둔 카테고리만 */
	static function category_key() {
		if (!is_category() || is_paged()) return '';
		$t = get_queried_object();
		$k = $t instanceof WP_Term ? 'cat-' . $t->slug : '';
		return isset(self::hero_data()[$k]) ? $k : '';
	}
	/** Astra 글 목록 맨 위에 히어로를 넣는다. 테마의 제목 상자는 CSS(body.picklog-cat-hero)로 숨긴다. */
	static function category_hero() {
		$k = self::category_key();
		if ($k) echo self::hero(['key' => $k]);
	}
	static function disable_comments($open, $post_id) { return self::is_test_page($post_id) ? false : $open; }

	static function register() {
		$u = plugins_url('assets/', __FILE__);
		wp_register_style('picklog-il', $u . 'app.css', [], self::VERSION);
		wp_register_script('picklog-saju-core', $u . 'saju-core.js', [], self::VERSION, true);
		wp_register_script('picklog-fortune', $u . 'fortune.js', ['picklog-saju-core'], self::VERSION, true);
		wp_register_script('picklog-ipip', $u . 'ipip.js', [], self::VERSION, true);
		wp_register_script('picklog-il', $u . 'app.js', ['picklog-ipip', 'picklog-fortune'], self::VERSION, true);
		wp_register_script('picklog-ttibti', $u . 'ttibti.js', [], self::VERSION, true);
		wp_register_script('picklog-tti-core', $u . 'tti-core.js', [], self::VERSION, true);
		wp_register_script('picklog-tti-today', $u . 'tti-today.js', ['picklog-tti-core'], self::VERSION, true);
		if (self::category_key()) wp_enqueue_style('picklog-il');   // 카테고리 히어로: 머리에서 불러 깜빡임 없이
	}

	static function mount($mode, $test = '') {
		static $inlined = false;
		if (!wp_script_is('picklog-il', 'registered')) self::register(); // block themes render content before wp_enqueue_scripts
		wp_enqueue_style('picklog-il');
		wp_enqueue_script('picklog-il');
		if (!$inlined) {
			$u = plugins_url('assets/', __FILE__);
			wp_add_inline_script('picklog-saju-core', 'window.PicklogIllustrationBase=' . wp_json_encode($u) . ';window.PicklogSajuData=' . wp_json_encode(['terms' => $u . 'solar-terms.json?v=' . self::VERSION, 'calendar' => $u . 'saju-data.json?v=' . self::VERSION]) . ';window.PicklogConfig=' . wp_json_encode(Picklog_Lab_Settings::front_config()) . ';', 'before');
			$inlined = true;
		}
		$test = in_array($test, self::TESTS, true) ? $test : '';
		return '<div class="pil-app" data-mode="' . esc_attr($mode) . '" data-test="' . esc_attr($test) . '" data-version="' . esc_attr(self::VERSION) . '"><p class="pil-loading">콘텐츠를 불러오는 중입니다…</p></div>';
	}
	static function render($atts = []) { $a = shortcode_atts(['test' => ''], $atts); return self::mount('all', sanitize_key($a['test'])); }
	static function personality() { return self::mount('personality'); }

	/** Server-rendered list of recent posts: [picklog_latest category="saju-guide" count="6" title="..."] */
	/** 최신 글 그림 카드. [picklog_latest category="saju-guide" count="3" title="사주 가이드" more="1"] — 대표 이미지가 없으면 분야 그림을 돌려 씀 */
	static function latest($atts = []) {
		$a = shortcode_atts(['category' => '', 'count' => 6, 'title' => '', 'more' => ''], $atts);
		$slug = sanitize_title($a['category']);
		$q = new WP_Query(['post_type' => 'post', 'post_status' => 'publish', 'posts_per_page' => max(1, min(24, (int) $a['count'])), 'category_name' => $slug, 'ignore_sticky_posts' => true, 'no_found_rows' => true]);
		if (!$q->have_posts()) return '';
		if (!wp_style_is('picklog-il', 'registered')) self::register();
		wp_enqueue_style('picklog-il');
		$u = plugins_url('assets/', __FILE__);
		$art = [
			'saju-guide' => ['card-saju.webp', 'saju-hero-autumn.webp', 'card-money.webp', 'saju-hero-winter.webp', 'card-animal.webp', 'saju-hero-spring.webp'],
			'fortune' => ['saju-hero-winter.webp', 'card-saju.webp', 'saju-hero-spring.webp'],
			'psychology' => ['card-bigfive.webp', 'card-type.webp', 'card-relation.webp', 'card-work.webp', 'card-stress.webp', 'card-career.webp', 'card-love.webp'],
		];
		$tone = $slug === 'psychology' ? 'psy' : 'saju';
		$h = '<section class="pil-app pil-latest pil-latest-' . $tone . '">';
		$more = '';
		if ($a['more'] && ($cat = get_category_by_slug($slug))) $more = '<a class="pil-latest-more" href="' . esc_url(get_category_link($cat)) . '">전체 보기 →</a>';
		if ($a['title'] || $more) $h .= '<div class="pil-latest-head">' . ($a['title'] ? '<h2 class="pil-latest-title">' . esc_html($a['title']) . '</h2>' : '') . $more . '</div>';
		$h .= '<ul class="pil-latest-list">';
		foreach ($q->posts as $p) {
			$cats = get_the_category($p->ID);
			$cs = $cats ? $cats[0]->slug : $slug;
			$pool = $art[$cs] ?? $art['saju-guide'];
			$img = get_the_post_thumbnail_url($p, 'medium_large');
			if (!$img) $img = $u . $pool[$p->ID % count($pool)];
			$h .= '<li><a href="' . esc_url(get_permalink($p)) . '"><span class="pil-latest-img"><img src="' . esc_url($img) . '" alt="" width="800" height="400" loading="lazy" decoding="async"></span>'
				. '<span class="pil-latest-txt"><span class="pil-latest-cat">' . esc_html($cats ? $cats[0]->name : '') . '</span><strong>' . esc_html(get_the_title($p)) . '</strong>'
				. '<span class="pil-latest-ex">' . esc_html(wp_trim_words(get_the_excerpt($p), 22, '…')) . '</span></span></a></li>';
		}
		return $h . '</ul></section>';
	}
	static function fortune() { return self::mount('fortune'); }
	static function compatibility() { return self::mount('compatibility'); }
	/** 히어로 문구·그림 (페이지 4개 + 카테고리 3개) */
	static function hero_data($season = 'autumn') {
		return [
			'home' => ['tone' => 'home', 'pill' => '사주 · 운세 · 성격검사 · 띠비티아이', 'title' => '나를 알아가는<br><mark>가장 재밌는</mark> 방법',
				'sub' => '정밀 만세력 사주부터 국제 공개 문항(IPIP) 성격검사까지. 회원가입 없이 무료로, 3분이면 결과가 나와요.',
				'chips' => ['무료 사주', '사주 궁합', 'Big Five', '연애·관계 테스트'], 'imgs' => ['card-saju.webp', 'card-type.webp', 'card-compat.webp']],
			'saju' => ['tone' => 'saju', 'pill' => '정밀 만세력 · 절입 시각 분 단위 반영', 'title' => '<mark>무료</mark> 사주 풀이<br>& 오늘의 운세',
				'sub' => '생년월일시로 사주 원국을 세우고 오늘·이번 달·올해 운세와 10년 대운까지 풀어 드려요. 음력·윤달도 그대로 입력하세요.',
				'chips' => ['오늘의 운세', '올해 운세', '10년 대운', '음력·윤달'], 'imgs' => ['saju-hero-' . $season . '.webp']],
			'gunghap' => ['tone' => 'gunghap', 'pill' => '일간 · 일지 · 띠 · 오행 비교', 'title' => '우리 둘<br><mark>사주 궁합</mark>',
				'sub' => '두 사람의 생년월일만 넣으면 전통 명리학의 다섯 가지 관계를 한 번에 비교해요. 상대 정보는 저장하지 않아요.',
				'chips' => ['천간합', '육합·삼합', '충·원진', '오행 보완'], 'imgs' => ['card-compat.webp', 'card-love.webp']],
			'bigfive' => ['tone' => 'bigfive', 'pill' => 'IPIP 50문항 · 약 7~10분', 'title' => '<mark>Big Five</mark><br>성격검사',
				'sub' => '심리학에서 가장 널리 쓰는 성격 5요인을 0~100점으로 보여 줘요. 연구용 공개 문항(Goldberg, 1992)을 한국어로 옮겼어요.',
				'chips' => ['외향성', '친화성', '성실성', '정서 안정성', '개방성'], 'imgs' => ['card-bigfive.webp', 'card-work.webp']],
			'cat-saju-guide' => ['tone' => 'saju', 'pill' => '사주 개념 해설 · 계산 예시 포함', 'title' => '<mark>사주 가이드</mark><br>개념부터 차근차근',
				'sub' => '사주팔자, 오행, 십성, 대운처럼 사주 결과를 읽는 데 필요한 개념을 예시와 함께 정확하게 풀어 드려요.',
				'chips' => ['사주팔자', '오행', '십성', '대운'], 'imgs' => ['card-saju.webp'], 'cta' => ['내 사주 무료로 보기', '/saju/']],
			'cat-psychology' => ['tone' => 'bigfive', 'pill' => 'Big Five · IPIP 연구 기반', 'title' => '<mark>성격 심리</mark><br>연구로 읽는 나',
				'sub' => '성격 5요인(Big Five)과 IPIP 연구를 바탕으로 성격과 행동, 관계를 이해하는 글을 모았어요. 출처를 밝힌 연구만 다뤄요.',
				'chips' => ['외향성', '성실성', '친화성', '관계·일'], 'imgs' => ['card-bigfive.webp', 'card-type.webp'], 'cta' => ['Big Five 성격검사 하기', '/big-five-test/']],
			'cat-fortune' => ['tone' => 'gunghap', 'pill' => '입춘 기준 정확한 띠 계산', 'title' => '<mark>띠별 · 신년운세</mark>',
				'sub' => '입춘 시각을 기준으로 띠를 정확하게 나눠 띠별 운세와 신년운세를 정리했어요. 재미와 자기 성찰용으로 읽어 주세요.',
				'chips' => ['띠별 운세', '신년운세', '삼재', '입춘 기준'], 'imgs' => ['saju-hero-' . $season . '.webp'], 'cta' => ['띠비티아이 해 보기', '/ttibti/']],
		];
	}
	/** 페이지 맨 위 그림 히어로. [picklog_hero key="home|saju|gunghap|bigfive"] — 테마 제목·앱 머리글은 CSS로 숨기고 이 h1이 대신한다 */
	static function hero($atts) {
		$a = shortcode_atts(['key' => 'home'], $atts);
		if (!wp_style_is('picklog-il', 'registered')) self::register();
		wp_enqueue_style('picklog-il');
		$u = plugins_url('assets/', __FILE__);
		$m = (int) wp_date('n');
		$season = $m >= 3 && $m <= 5 ? 'spring' : ($m >= 6 && $m <= 8 ? 'summer' : ($m >= 9 && $m <= 11 ? 'autumn' : 'winter'));
		$H = self::hero_data($season);
		$h = $H[$a['key']] ?? $H['home'];
		$imgs = '';
		foreach ($h['imgs'] as $i => $f) {
			$imgs .= '<img class="pk-hero-img pk-hero-img' . ($i + 1) . '" src="' . esc_url($u . $f) . '" alt="" width="800" height="400"' . ($i ? ' loading="lazy"' : ' fetchpriority="high"') . ' decoding="async">';
		}
		$chips = '';
		foreach ($h['chips'] as $c) $chips .= '<span>' . esc_html($c) . '</span>';
		return '<div class="pil-app pk-hero-wrap"><section class="pk-hero pk-hero-' . esc_attr($h['tone']) . ' pk-hero-n' . count($h['imgs']) . '"><div class="pk-hero-text">'
			. '<p class="pk-hero-pill">' . esc_html($h['pill']) . '</p><h1 class="pk-hero-title">' . wp_kses($h['title'], ['br' => [], 'mark' => []]) . '</h1>'
			. '<p class="pk-hero-sub">' . esc_html($h['sub']) . '</p><p class="pk-hero-chips">' . $chips . '</p>'
			. (!empty($h['cta']) ? '<p class="pk-hero-cta-row"><a class="pk-hero-cta" href="' . esc_url(home_url($h['cta'][1])) . '">' . esc_html($h['cta'][0]) . ' →</a></p>' : '') . '</div>'
			. '<div class="pk-hero-art">' . $imgs . '</div></section></div>';
	}
	/** 띠비티아이: 태어난 해(+달·일) × MBTI 재미 풀이. [picklog_ttibti] — 계산은 브라우저에서만, 저장하지 않음 */
	static function ttibti() {
		if (!wp_script_is('picklog-ttibti', 'registered')) self::register();
		wp_enqueue_style('picklog-il');
		wp_enqueue_script('picklog-ttibti');
		return '<div class="pil-app"><div class="pil-ttibti" data-base="' . esc_attr(plugins_url('assets/', __FILE__)) . '"><p class="pil-loading">콘텐츠를 불러오는 중입니다…</p></div></div>';
	}
	/** 오늘의 띠 운세: 12띠 등급·4가지 운·행운 항목·게임 보상 코드. [picklog_today_tti] — 띠블러쉬와 같은 계산 */
	static function today_tti() {
		if (!wp_script_is('picklog-tti-today', 'registered')) self::register();
		wp_enqueue_style('picklog-il');
		wp_enqueue_script('picklog-tti-today');
		return '<div class="pil-app"><div class="pil-today"><p class="pil-loading">오늘의 띠 운세를 불러오는 중입니다…</p></div></div>';
	}
	/** 띠블러쉬 게임: 화면 안에 넣고, 전체 화면으로 하기 버튼. [picklog_game] */
	static function game() {
		wp_enqueue_style('picklog-il');
		$src = plugins_url('assets/game/index.html', __FILE__) . '?v=' . self::VERSION;
		return '<div class="pil-app pil-game"><p class="pil-game-top"><a class="pil-game-full" href="' . esc_url($src) . '">⛶ 전체 화면</a>'
			. '<a class="pil-game-fortune" href="' . esc_url(home_url('/today-tti/')) . '">🎁 띠 운세 · 보상 코드</a></p>'
			. '<iframe class="pil-game-frame" src="' . esc_url($src) . '" title="띠블러쉬 게임" loading="lazy" allow="fullscreen; autoplay"></iframe></div>';
	}
}
Picklog_Interactive_Lab::init();

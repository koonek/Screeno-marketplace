<?php
/**
 * Blog – výpis článků [nkzmp_blog] a úprava detailu článku.
 *
 * Články = běžné WordPress příspěvky (Příspěvky → Přidat), kategorie
 * = rubriky blogu. Výpis: velký první článek, pod ním mřížka karet
 * (obrázek, rubrika, datum, titulek, perex), filtr rubrik a stránkování.
 * Detail článku: rubrika, datum a doba čtení nad textem, čitelná šířka
 * textu a na konci „Další články" + odkaz zpět na blog.
 *
 * Stránka „Blog" se při prvním načtení administrace založí jako koncept
 * (se shortcodem) – správce ji zveřejní a přidá do menu.
 *
 * @package NKZMP\Storefront
 */

namespace NKZMP\Storefront;

defined( 'ABSPATH' ) || exit;

final class Blog {

	private const PAGE_FLAG = 'nkzmp_blog_page_id';
	private const PER_PAGE  = 12;

	private static ?Blog $instance = null;
	private bool $css = false;
	private bool $in_wrap = false;

	public static function instance(): Blog {
		return self::$instance ??= new self();
	}

	public function init(): void {
		add_shortcode( 'nkzmp_blog', [ $this, 'shortcode' ] );
		add_shortcode( 'nkzmp_blog_latest', [ $this, 'latest_shortcode' ] );
		add_action( 'template_redirect', [ $this, 'redirect_old_listing' ], 1 );
		add_action( 'admin_init', [ $this, 'maybe_create_page' ] );
		add_filter( 'the_content', [ $this, 'single_wrap' ], 20 );
		add_filter( 'body_class', [ $this, 'body_class' ] );
		// Fotky v článku jsou vždy přes šířku textu – ať prohlížeč vezme
		// velkou verzi i u fotky vložené v editoru jako malý náhled
		// (jinak by byla roztažená a rozmazaná).
		add_filter( 'wp_calculate_image_sizes', [ $this, 'image_sizes' ], 20 );
		// Odkazy ve tvaru „http://https://…" (editor předvyplní http://
		// a vloží se za něj celá adresa) – po kliknutí končily chybou.
		add_filter( 'the_content', [ self::class, 'fix_double_scheme' ], 8 );
		add_filter( 'wp_content_img_tag', [ $this, 'bigger_image' ], 20, 3 );
	}

	/**
	 * Opraví zdvojené protokoly v odkazech a obrázcích obsahu:
	 * http://https://web.cz → https://web.cz (i http://http://, https://http://).
	 *
	 * @param string $content
	 */
	public static function fix_double_scheme( $content ) {
		if ( ! is_string( $content ) || stripos( $content, '://' ) === false ) {
			return $content;
		}
		return (string) preg_replace( '#(["\'\s=(])https?://+(https?://)#i', '$1$2', $content );
	}

	/** @param string $sizes */
	public function image_sizes( $sizes ) {
		return is_singular( 'post' ) && in_the_loop() ? '(max-width: 760px) 100vw, 720px' : $sizes;
	}

	/**
	 * Malý náhled v textu článku → velká verze téže fotky.
	 *
	 * @param string $html
	 * @param string $context
	 * @param int    $attachment_id
	 */
	public function bigger_image( $html, $context = '', $attachment_id = 0 ) {
		if ( ! is_singular( 'post' ) || (int) $attachment_id <= 0 || ! preg_match( '/\bsize-(thumbnail|medium|medium_large)\b/', (string) $html ) ) {
			return $html;
		}
		$big = wp_get_attachment_image_src( (int) $attachment_id, 'large' );
		if ( ! $big ) {
			return $html;
		}
		$html = preg_replace( '/\ssrc="[^"]*"/', ' src="' . esc_url( $big[0] ) . '"', (string) $html, 1 );
		$set  = wp_get_attachment_image_srcset( (int) $attachment_id, 'large' );
		$html = preg_replace( '/\ssrcset="[^"]*"/', '', $html );
		$html = preg_replace( '/\ssizes="[^"]*"/', '', $html );
		if ( $set ) {
			$html = str_replace( '<img ', '<img srcset="' . esc_attr( $set ) . '" sizes="(max-width: 760px) 100vw, 720px" ', $html );
		}
		return $html;
	}

	/**
	 * Výpis článků býval na /blog/. Když ho správce přesune (např. /clanky/),
	 * staré odkazy (newsletter, sítě, Google) vedou na novou adresu.
	 * Jen když na /blog/ opravdu nic není – články /blog/nazev/ se netýká.
	 */
	public function redirect_old_listing(): void {
		if ( ! is_404() ) {
			return;
		}
		global $wp;
		$path = trim( (string) ( $wp->request ?? '' ), '/' );
		if ( ! preg_match( '#^blog(?:/page/(\d+))?$#', $path, $m ) ) {
			return;
		}
		$target = self::page_url();
		if ( trim( (string) wp_parse_url( $target, PHP_URL_PATH ), '/' ) === trim( (string) wp_parse_url( home_url( '/blog/' ), PHP_URL_PATH ), '/' ) ) {
			return; // výpis nikam nepřesunutý, není kam přesměrovat
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- veřejný odkaz, parametry se jen předají dál.
		$args = array_map( 'rawurlencode', array_filter( wp_unslash( $_GET ), 'is_string' ) );
		if ( ! empty( $m[1] ) ) {
			$args['strana'] = (int) $m[1];
		}
		wp_safe_redirect( $args ? add_query_arg( $args, $target ) : $target, 301 );
		exit;
	}

	public static function page_url(): string {
		$id  = (int) get_option( self::PAGE_FLAG, 0 );
		$url = $id > 0 && get_post_status( $id ) === 'publish' ? get_permalink( $id ) : '';
		return $url ? (string) $url : home_url( '/blog/' );
	}

	/** Stránku „Blog" založit jednou jako koncept. */
	public function maybe_create_page(): void {
		if ( get_option( self::PAGE_FLAG ) !== false || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$existing = get_page_by_path( 'blog' );
		$id = $existing ? (int) $existing->ID : (int) wp_insert_post( [
			'post_type'    => 'page',
			'post_status'  => 'draft',
			'post_title'   => 'Blog',
			'post_name'    => 'blog',
			'post_content' => '[nkzmp_blog]',
		] );
		update_option( self::PAGE_FLAG, $id, false );
	}

	/** @param string[] $classes */
	public function body_class( $classes ): array {
		$classes = (array) $classes;
		if ( is_singular( 'post' ) ) {
			$classes[] = 'nkzmp-blog-single';
		}
		return $classes;
	}

	/* ============================================================ výpis */

	/** @param array|string $atts */
	public function shortcode( $atts ): string {
		$atts  = shortcode_atts( [ 'per_page' => self::PER_PAGE, 'category' => '' ], (array) $atts, 'nkzmp_blog' );
		$paged = max( 1, (int) get_query_var( 'paged' ), (int) get_query_var( 'page' ), isset( $_GET['strana'] ) ? (int) $_GET['strana'] : 1 ); // phpcs:ignore WordPress.Security.NonceVerification
		$cat   = isset( $_GET['rubrika'] ) ? sanitize_title( wp_unslash( (string) $_GET['rubrika'] ) ) : sanitize_title( (string) $atts['category'] ); // phpcs:ignore WordPress.Security.NonceVerification

		$args = [
			'post_type'           => 'post',
			'post_status'         => 'publish',
			'posts_per_page'      => max( 1, min( 48, (int) $atts['per_page'] ) ),
			'paged'               => $paged,
			'ignore_sticky_posts' => false,
		];
		if ( $cat !== '' ) {
			$args['category_name'] = $cat;
		}
		$q = new \WP_Query( $args );

		ob_start();
		$this->css();
		echo '<div class="nkzmp-blog">';
		$this->rubrics( $cat );
		if ( ! $q->have_posts() ) {
			echo '<p class="nkzmp-blog__empty">' . esc_html__( 'Brzy tu najdeš první články.', 'nkz-mp-storefront' ) . '</p></div>';
			return (string) ob_get_clean();
		}
		$i = 0;
		echo '<div class="nkzmp-blog__grid">';
		while ( $q->have_posts() ) {
			$q->the_post();
			$this->card( (int) get_the_ID(), $i === 0 && $paged === 1 && $cat === '' );
			++$i;
		}
		echo '</div>';
		wp_reset_postdata();

		if ( $q->max_num_pages > 1 ) {
			$base = remove_query_arg( 'strana' );
			echo '<nav class="nkzmp-blog__pages">';
			echo paginate_links( [ // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				'base'      => add_query_arg( 'strana', '%#%', $base ),
				'format'    => '',
				'current'   => $paged,
				'total'     => (int) $q->max_num_pages,
				'prev_text' => '←',
				'next_text' => '→',
				'mid_size'  => 1,
			] );
			echo '</nav>';
		}
		echo '</div>';
		return (string) ob_get_clean();
	}

	/**
	 * Nejnovější články na homepage: karty vedle sebe a tlačítko na blog, bez
	 * rubrik a stránkování. Nadpis sekce se dělá v Elementoru.
	 *
	 * [nkzmp_blog_latest count="3" category="rubrika" button="Všechny články"]
	 * Prázdné button="" tlačítko schová.
	 *
	 * @param array|string $atts
	 */
	public function latest_shortcode( $atts ): string {
		$atts = shortcode_atts( [ 'count' => 3, 'category' => '', 'button' => __( 'Všechny články', 'nkz-mp-storefront' ) ], (array) $atts, 'nkzmp_blog_latest' );
		$args = [
			'post_type'           => 'post',
			'post_status'         => 'publish',
			'posts_per_page'      => max( 1, min( 12, (int) $atts['count'] ) ),
			'ignore_sticky_posts' => true,
			'no_found_rows'       => true,
		];
		if ( (string) $atts['category'] !== '' ) {
			$args['category_name'] = sanitize_title( (string) $atts['category'] );
		}
		$q = new \WP_Query( $args );
		if ( ! $q->have_posts() ) {
			return ''; // žádné články = na homepage nic, ne prázdná sekce
		}
		ob_start();
		$this->css();
		echo '<div class="nkzmp-blog nkzmp-blog--latest"><div class="nkzmp-blog__grid' . ( (int) $q->post_count === 2 || (int) $q->post_count === 4 ? ' is-two' : '' ) . '">';
		while ( $q->have_posts() ) {
			$q->the_post();
			$this->card( (int) get_the_ID(), false, 'h3' );
		}
		wp_reset_postdata();
		echo '</div>';
		if ( trim( (string) $atts['button'] ) !== '' ) {
			echo '<p class="nkzmp-blog__all"><a href="' . esc_url( self::page_url() ) . '">' . esc_html( (string) $atts['button'] ) . '</a></p>';
		}
		echo '</div>';
		return (string) ob_get_clean();
	}

	private function rubrics( string $current ): void {
		$terms = get_terms( [ 'taxonomy' => 'category', 'hide_empty' => true, 'exclude' => [ (int) get_option( 'default_category' ) ] ] );
		if ( is_wp_error( $terms ) || ! $terms ) {
			return;
		}
		$base = remove_query_arg( [ 'rubrika', 'strana' ] );
		echo '<ul class="nkzmp-blog__rubrics">';
		printf( '<li><a href="%s"%s>%s</a></li>', esc_url( $base ), $current === '' ? ' class="is-on"' : '', esc_html__( 'Vše', 'nkz-mp-storefront' ) );
		foreach ( $terms as $t ) {
			printf(
				'<li><a href="%s"%s>%s</a></li>',
				esc_url( add_query_arg( 'rubrika', $t->slug, $base ) ),
				$current === $t->slug ? ' class="is-on"' : '',
				esc_html( $t->name )
			);
		}
		echo '</ul>';
	}

	/**
	 * Fotka karty: náhledový obrázek, a když chybí, první fotka z textu
	 * článku (ať karta není prázdný šedý rámeček).
	 */
	private static function card_image( int $id, bool $big ): string {
		$size = $big ? 'large' : 'medium_large';
		$attr = [ 'loading' => $big ? 'eager' : 'lazy' ];
		if ( has_post_thumbnail( $id ) ) {
			return (string) get_the_post_thumbnail( $id, $size, $attr );
		}
		$content = (string) get_post_field( 'post_content', $id );
		if ( preg_match( '/wp-image-(\d+)/', $content, $m ) && wp_attachment_is_image( (int) $m[1] ) ) {
			return (string) wp_get_attachment_image( (int) $m[1], $size, false, $attr );
		}
		if ( preg_match( '/<img[^>]+src="([^"]+)"/i', $content, $m ) ) {
			return '<img src="' . esc_url( $m[1] ) . '" alt="" loading="' . esc_attr( $attr['loading'] ) . '">';
		}
		return '';
	}

	private function card( int $id, bool $big, string $tag = 'h2' ): void {
		$cat  = self::rubric( $id );
		$link = get_permalink( $id );
		echo '<article class="nkzmp-blog__card' . ( $big ? ' is-big' : '' ) . '">';
		echo '<a class="nkzmp-blog__img" href="' . esc_url( $link ) . '" tabindex="-1" aria-hidden="true">';
		echo self::card_image( $id, $big ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '</a><div class="nkzmp-blog__body">';
		echo '<p class="nkzmp-blog__meta">' . ( $cat ? '<span>' . esc_html( $cat ) . '</span>' : '' ) . '<time datetime="' . esc_attr( get_the_date( 'c', $id ) ) . '">' . esc_html( get_the_date( 'j. n. Y', $id ) ) . '</time></p>';
		echo '<' . tag_escape( $tag ) . ' class="nkzmp-blog__title"><a href="' . esc_url( $link ) . '">' . esc_html( get_the_title( $id ) ) . '</a></' . tag_escape( $tag ) . '>';
		echo '<p class="nkzmp-blog__excerpt">' . esc_html( wp_trim_words( self::excerpt( $id ), $big ? 40 : 22 ) ) . '</p>';
		echo '</div></article>';
	}

	/**
	 * Perex bez filtru the_content – get_the_excerpt() by u článku bez
	 * ručního perexu spustil the_content a v detailu článku tím znovu
	 * vykreslil „Další články" (nekonečná smyčka).
	 */
	private static function excerpt( int $id ): string {
		$post = get_post( $id );
		if ( ! $post ) {
			return '';
		}
		$text = $post->post_excerpt !== '' ? $post->post_excerpt : $post->post_content;
		return trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( strip_shortcodes( excerpt_remove_blocks( $text ) ) ) ) );
	}

	private static function rubric( int $id ): string {
		$default = (int) get_option( 'default_category' );
		foreach ( (array) get_the_category( $id ) as $c ) {
			if ( (int) $c->term_id !== $default ) {
				return (string) $c->name;
			}
		}
		return '';
	}

	/** Odhad doby čtení (200 slov / min). */
	public static function reading_minutes( string $content ): int {
		$words = str_word_count( wp_strip_all_tags( $content ), 0, 'áčďéěíňóřšťúůýžÁČĎÉĚÍŇÓŘŠŤÚŮÝŽ' );
		return max( 1, (int) round( $words / 200 ) );
	}

	/* ============================================================ detail */

	/** Detail článku: hlavička nad textem, „Další články" pod ním. */
	public function single_wrap( $content ): string {
		$content = (string) $content;
		if ( $this->in_wrap || ! is_singular( 'post' ) || ! in_the_loop() || ! is_main_query() || (int) get_the_ID() !== (int) get_queried_object_id() ) {
			return $content;
		}
		$this->in_wrap = true;
		$id  = (int) get_the_ID();
		$cat = self::rubric( $id );
		ob_start();
		$this->css();
		echo '<div class="nkzmp-post">';
		$this->head( $id, $cat, $content );
		// Šablona webu náhledový obrázek článku nevypisuje – dáme ho pod datum.
		if ( has_post_thumbnail( $id ) && strpos( $content, 'wp-image-' . (int) get_post_thumbnail_id( $id ) ) === false ) {
			echo '<figure class="nkzmp-post__cover">' . get_the_post_thumbnail( $id, 'large', [ 'loading' => 'eager' ] ) . '</figure>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '<div class="nkzmp-post__text">' . $content . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- obsah příspěvku.

		$more = get_posts( [ 'post_type' => 'post', 'post_status' => 'publish', 'posts_per_page' => 3, 'post__not_in' => [ $id ], 'ignore_sticky_posts' => true ] );
		if ( $more ) {
			echo '<section class="nkzmp-post__more"><h2>' . esc_html__( 'Další články', 'nkz-mp-storefront' ) . '</h2><div class="nkzmp-blog__grid">';
			foreach ( $more as $p ) {
				$this->card( (int) $p->ID, false );
			}
			echo '</div></section>';
		}
		echo '<p class="nkzmp-post__back"><a href="' . esc_url( self::page_url() ) . '">← ' . esc_html__( 'Všechny články', 'nkz-mp-storefront' ) . '</a></p>';
		echo '</div>';
		$this->in_wrap = false;
		return (string) ob_get_clean();
	}

	/**
	 * Hlavička článku: zpět na blog → rubrika → nadpis → perex → autor
	 * s datem a dobou čtení → čára. Nadpis šablony webu se skryje (CSS),
	 * ať je na stránce jeden.
	 */
	private function head( int $id, string $cat, string $content ): void {
		$post   = get_post( $id );
		$author = $post ? (int) $post->post_author : 0;
		$name   = $author ? (string) get_the_author_meta( 'display_name', $author ) : '';
		$name   = (string) apply_filters( 'nkzmp/v1/blog/author_name', $name !== '' ? $name : get_bloginfo( 'name' ), $id );
		$lead   = $post && trim( (string) $post->post_excerpt ) !== '' ? trim( (string) $post->post_excerpt ) : '';
		$parts  = preg_split( '/\s+/u', trim( $name ) ) ?: [ $name ];
		$init   = mb_strtoupper( mb_substr( (string) ( $parts[0] ?? '' ), 0, 1 ) . mb_substr( (string) ( count( $parts ) > 1 ? end( $parts ) : '' ), 0, 1 ) );
		$photo  = (string) apply_filters( 'nkzmp/v1/blog/author_photo', '', $author, $id );

		echo '<header class="nkzmp-post__head">';
		echo '<a class="nkzmp-post__up" href="' . esc_url( self::page_url() ) . '">← ' . esc_html__( 'Všechny články', 'nkz-mp-storefront' ) . '</a>';
		if ( $cat !== '' ) {
			echo '<p class="nkzmp-post__rubric">' . esc_html( $cat ) . '</p>';
		}
		echo '<h1 class="nkzmp-post__title">' . esc_html( get_the_title( $id ) ) . '</h1>';
		if ( $lead !== '' ) {
			echo '<p class="nkzmp-post__lead">' . esc_html( $lead ) . '</p>';
		}
		echo '<div class="nkzmp-post__byline">';
		echo $photo !== ''
			? '<img class="nkzmp-post__avatar" src="' . esc_url( $photo ) . '" alt="" width="48" height="48">'
			: '<span class="nkzmp-post__avatar" aria-hidden="true">' . esc_html( $init ) . '</span>';
		echo '<span class="nkzmp-post__by"><strong>' . esc_html( $name ) . '</strong><span>'
			. '<time datetime="' . esc_attr( get_the_date( 'c', $id ) ) . '">' . esc_html( get_the_date( 'j. n. Y', $id ) ) . '</time> · '
			/* translators: %d: minuty */
			. esc_html( sprintf( __( '%d min čtení', 'nkz-mp-storefront' ), self::reading_minutes( $content ) ) )
			. '</span></span></div>';
		echo '</header>';
	}

	private function css(): void {
		if ( $this->css ) {
			return;
		}
		$this->css = true;
		?>
		<style>
		.nkzmp-blog,.nkzmp-post,body.nkzmp-blog-single .entry-title,body.nkzmp-blog-single .page-header h1{--nb-accent:var(--nkzmp-color-accent,#0060FF);--nb-font:'Fabio XM AOZ','Fabio XM static',-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,'Helvetica Neue',Arial,sans-serif;font-family:var(--nb-font)}
		.nkzmp-blog{margin:0 auto;max-width:1200px;padding-bottom:96px}
		/* Všechny fotky blogu v jednom poměru 3:2 (výpis, náhled článku
		   i fotky v textu) – ať je jedno, jak velkou fotku kdo nahraje. */
		/* Detail článku ve stylu webu: značkové písmo, modré nadpisy a odkazy
		   (šablona jinak dává systémové písmo, šedý text a růžové odkazy). */
		/* Nadpis šablony skrytý – článek má vlastní hlavičku (níž). */
		body.nkzmp-blog-single .page-header,body.nkzmp-blog-single .entry-title{display:none!important}
		.nkzmp-post__head{max-width:900px;margin:0 0 36px;padding:0 0 32px;border-bottom:1px solid rgba(17,17,17,.12)}
		.nkzmp-post__up{display:inline-block;margin:0 0 28px;font-size:15px;font-weight:500;color:#111!important;text-decoration:none!important}
		.nkzmp-post__up:hover{color:var(--nb-accent)!important}
		.nkzmp-post__rubric{margin:0 0 10px;color:var(--nb-accent);font-size:13px;font-weight:600;letter-spacing:.08em;text-transform:uppercase}
		.nkzmp-post__title{margin:0 0 18px!important;font-family:var(--nb-font)!important;color:var(--nb-accent)!important;font-size:clamp(32px,5vw,52px)!important;line-height:1.1!important;font-weight:500!important;letter-spacing:-.015em}
		.nkzmp-post__lead{max-width:760px;margin:0 0 26px;font-size:clamp(18px,2vw,22px);line-height:1.5;color:rgba(17,17,17,.62)}
		.nkzmp-post__byline{display:flex;align-items:center;gap:12px}
		.nkzmp-post__avatar{flex:0 0 48px;width:48px;height:48px;border-radius:50%;object-fit:cover;display:inline-flex;align-items:center;justify-content:center;background:#eef4ff;color:var(--nb-accent);font-weight:600;font-size:16px;letter-spacing:.02em}
		.nkzmp-post__by{display:flex;flex-direction:column;gap:2px;line-height:1.3}
		.nkzmp-post__by strong{font-size:15px;font-weight:600;color:#111}
		.nkzmp-post__by > span{font-size:14px;color:rgba(17,17,17,.6)}
		.nkzmp-post__cover{margin:0 0 32px;max-width:900px}
		.nkzmp-post__cover img{display:block;width:100%!important;height:auto!important;max-height:none!important;aspect-ratio:3/2!important;object-fit:cover;border-radius:16px}
		.nkzmp-post__text{color:#111}
		.nkzmp-post__text p,.nkzmp-post__text li{color:#111}
		.nkzmp-post__text h2,.nkzmp-post__text h3,.nkzmp-post__text h4{font-family:var(--nb-font);color:var(--nb-accent);font-weight:500;letter-spacing:-.01em}
		.nkzmp-post__text a,.nkzmp-post__text a:visited{color:var(--nb-accent);text-decoration:underline;text-decoration-thickness:1px;text-underline-offset:3px}
		.nkzmp-post__text a:hover{text-decoration-thickness:2px}
		.nkzmp-post__text strong{font-weight:600}
		.nkzmp-blog__rubrics{list-style:none;margin:0 0 28px;padding:0;display:flex;flex-wrap:wrap;gap:8px}
		.nkzmp-blog__rubrics a{display:inline-block;padding:8px 16px;border-radius:999px;background:#f2f2f2;color:#111;text-decoration:none;font-size:14px;font-weight:500}
		.nkzmp-blog__rubrics a.is-on,.nkzmp-blog__rubrics a:hover{background:#111;color:#fff}
		.nkzmp-blog__grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:32px 24px}
		.nkzmp-blog__card{display:flex;flex-direction:column;gap:14px;min-width:0}
		.nkzmp-blog__img{display:block;aspect-ratio:3/2;border-radius:12px;overflow:hidden;background:#f3f1ec}
		.nkzmp-blog__img img{width:100%!important;height:100%!important;max-height:none!important;object-fit:cover;display:block;transition:transform .4s ease}
		.nkzmp-blog__card:hover .nkzmp-blog__img img{transform:scale(1.03)}
		.nkzmp-blog__body{display:flex;flex-direction:column;gap:8px}
		.nkzmp-blog__meta{display:flex;flex-wrap:wrap;align-items:center;gap:6px 12px;margin:0;font-size:13px;color:rgba(17,17,17,.6)}
		.nkzmp-blog__meta span{color:var(--nb-accent);font-weight:600;text-transform:uppercase;letter-spacing:.06em;font-size:12px}
		.nkzmp-blog__meta em{font-style:normal}
		.nkzmp-blog__title{margin:0;font-family:var(--nb-font,inherit);font-size:22px;line-height:1.25;font-weight:500;letter-spacing:-.01em}
		.nkzmp-blog__title a{color:var(--nb-accent,#0060FF);text-decoration:none}
		.nkzmp-blog__title a:hover{text-decoration:underline;text-underline-offset:3px}
		.nkzmp-blog__excerpt{margin:0;font-size:15px;line-height:1.55;color:rgba(17,17,17,.72)}
		.nkzmp-blog__card.is-big{grid-column:1/-1;display:grid;grid-template-columns:3fr 2fr;gap:32px;align-items:center}
		.nkzmp-blog__card.is-big .nkzmp-blog__img{aspect-ratio:3/2}
		.nkzmp-blog__card.is-big .nkzmp-blog__title{font-size:34px}
		.nkzmp-blog__card.is-big .nkzmp-blog__excerpt{font-size:17px}
		.nkzmp-blog.nkzmp-blog--latest{max-width:none;width:100%;padding-bottom:0}
		@media(min-width:901px){.nkzmp-blog--latest .nkzmp-blog__grid.is-two{grid-template-columns:repeat(2,minmax(0,1fr))}}
		.nkzmp-blog__all{display:flex;justify-content:center;margin:36px 0 0}
		.nkzmp-blog__all a,.nkzmp-blog__all a:visited{display:inline-flex;align-items:center;padding:14px 30px;border-radius:999px;background:var(--nb-accent)!important;color:#fff!important;-webkit-text-fill-color:#fff!important;font-size:15px;font-weight:500;line-height:1.2;text-decoration:none!important}
		.nkzmp-blog__all a:hover,.nkzmp-blog__all a:focus-visible{background:var(--nkzmp-color-accent-hover,#0047c2)!important}
		.nkzmp-blog__empty{padding:40px 0;font-size:17px;color:rgba(17,17,17,.6)}
		.nkzmp-blog__pages{margin:40px 0 0;display:flex;justify-content:center;gap:6px}
		.nkzmp-blog__pages .page-numbers{display:inline-flex;min-width:40px;height:40px;align-items:center;justify-content:center;border-radius:999px;text-decoration:none;color:#111;border:1px solid rgba(17,17,17,.15)}
		.nkzmp-blog__pages .page-numbers.current{background:#111;color:#fff;border-color:#111}
		.nkzmp-post{--nb-accent:var(--nkzmp-color-accent,#0060FF)}
		.nkzmp-post__meta{margin:0 0 24px}
		.nkzmp-post__text{max-width:720px;font-size:18px;line-height:1.7}
		/* Fotky v textu článku: na velikosti zvolené v editoru nezáleží.
		   Jedna fotka = přes celou šířku textu (3:2), dvě vedle sebe
		   (galerie, dvě fotky v odstavci, sloupce) = stejně velké na výšku. */
		.nkzmp-post__text img{display:block;width:100%!important;max-width:100%!important;height:auto!important;max-height:none!important;aspect-ratio:3/2!important;object-fit:cover;border-radius:12px;margin:0;float:none!important}
		.nkzmp-post__text figure,.nkzmp-post__text .wp-caption,.nkzmp-post__text .wp-block-image,.nkzmp-post__text p:has(> img:only-child),.nkzmp-post__text p:has(> a:only-child > img){width:100%!important;max-width:100%!important;margin:1.6em 0!important;float:none!important;padding:0!important}
		.nkzmp-post__text .alignleft,.nkzmp-post__text .alignright,.nkzmp-post__text .aligncenter{float:none!important;margin-left:0!important;margin-right:0!important}
		.nkzmp-post__text figcaption,.nkzmp-post__text .wp-caption-text{margin:8px 0 0!important;padding:0!important;font-size:14px;line-height:1.45;color:rgba(17,17,17,.6);text-align:left}
		.nkzmp-post__text .wp-block-gallery,.nkzmp-post__text .gallery,.nkzmp-post__text p:has(> img + img),.nkzmp-post__text p:has(> a + a > img),.nkzmp-post__text p:has(> img + br + img){display:grid!important;grid-template-columns:repeat(2,minmax(0,1fr))!important;gap:16px!important;margin:1.6em 0!important;width:100%!important}
		.nkzmp-post__text .wp-block-gallery > figure,.nkzmp-post__text .gallery .gallery-item,.nkzmp-post__text .wp-block-gallery .wp-block-image{width:auto!important;max-width:none!important;margin:0!important;flex:none!important}
		.nkzmp-post__text .gallery br,.nkzmp-post__text p:has(> img + img) > br,.nkzmp-post__text p:has(> img + br + img) > br{display:none}
		.nkzmp-post__text .wp-block-gallery img,.nkzmp-post__text .gallery img,.nkzmp-post__text p:has(> img + img) img,.nkzmp-post__text p:has(> a + a > img) img,.nkzmp-post__text p:has(> img + br + img) img,.nkzmp-post__text .wp-block-column img{aspect-ratio:4/5!important;height:100%!important}
		.nkzmp-post__text .wp-block-gallery figcaption{position:static!important;background:none!important;color:rgba(17,17,17,.6)!important;padding:0!important;margin:8px 0 0!important}
		.nkzmp-post__text .wp-block-columns{gap:16px!important;margin:1.6em 0!important}
		@media(max-width:600px){.nkzmp-post__text .wp-block-gallery,.nkzmp-post__text .gallery,.nkzmp-post__text p:has(> img + img){gap:10px!important}}
		.nkzmp-post__text h2{font-size:28px;line-height:1.25;margin:1.6em 0 .5em}
		.nkzmp-post__text h3{font-size:22px;margin:1.4em 0 .4em}
		.nkzmp-post__text blockquote{margin:1.5em 0;padding:4px 0 4px 20px;border-left:3px solid var(--nb-accent);font-size:20px}
		.nkzmp-post__more{margin:64px 0 0;padding:40px 0 0;border-top:1px solid rgba(17,17,17,.1)}
		.nkzmp-post__more h2{font-size:26px;margin:0 0 24px}
		.nkzmp-post__back{margin:48px 0 0;padding-bottom:96px}
		.nkzmp-post__back a{color:var(--nb-accent);font-weight:600;text-decoration:none}
		@media(max-width:900px){.nkzmp-blog__grid{grid-template-columns:repeat(2,minmax(0,1fr))}.nkzmp-blog__card.is-big{grid-template-columns:1fr;gap:16px}.nkzmp-blog__card.is-big .nkzmp-blog__title{font-size:26px}}
		@media(max-width:600px){.nkzmp-blog__grid{grid-template-columns:1fr}.nkzmp-post__text{font-size:17px}.nkzmp-blog,.nkzmp-post__back{padding-bottom:64px}.nkzmp-blog.nkzmp-blog--latest{padding-bottom:0}}
		</style>
		<?php
	}
}

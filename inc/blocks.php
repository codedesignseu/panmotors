<?php
/**
 * Gutenberg + ACF Blocks (D11, docs/blocks.md).
 *
 * Every page is a list of blocks. Sections are ACF Blocks in blocks/<name>/ (block.json +
 * render.php); render.php gathers the data and passes it to the section view in template-parts/.
 * This file registers them and keeps the editor inside the design: allowed blocks, editor
 * settings, editor styles and script, and the front-end guards that keep the HTML unchanged.
 *
 * @package panmotors
 */

defined( 'ABSPATH' ) || exit;

/**
 * Core blocks the client may use for plain text on inner pages.
 */
const PANMOTORS_CORE_BLOCKS = array(
	'core/block',
	'core/heading',
	'core/paragraph',
	'core/list',
	'core/list-item',
	'core/image',
	'core/quote',
	'core/buttons',
	'core/button',
	'core/embed', // YouTube, Vimeo and Instagram only (editor.js, panmotors_embed_providers()).
);

/**
 * Embed providers the client may use.
 */
const PANMOTORS_EMBED_HOSTS = array( 'youtube.com', 'youtu.be', 'vimeo.com', 'instagram.com' );

/**
 * Register every block in blocks/.
 */
function panmotors_register_blocks() {
	if ( ! function_exists( 'acf_register_block_type' ) ) {
		return;
	}
	foreach ( glob( PANMOTORS_DIR . '/blocks/*/block.json' ) as $json ) {
		register_block_type( dirname( $json ) );
	}
}
add_action( 'init', 'panmotors_register_blocks', 5 );

/**
 * "Pan Motors" block category, first in the inserter.
 *
 * @param array $categories Categories.
 * @return array
 */
function panmotors_block_category( $categories ) {
	array_unshift(
		$categories,
		array(
			'slug'  => 'panmotors',
			'title' => __( 'Pan Motors', 'panmotors' ),
			'icon'  => null,
		)
	);
	return $categories;
}
add_filter( 'block_categories_all', 'panmotors_block_category' );

/**
 * Inserter previews use the real content: the data of the same block on the homepage (or in a
 * synced pattern), so images and cars show as they do on the site. Admin only.
 *
 * @param array $metadata block.json metadata.
 * @return array
 */
function panmotors_block_examples( $metadata ) {
	if ( ! is_admin() || 0 !== strpos( $metadata['name'] ?? '', 'pm/' ) ) {
		return $metadata;
	}
	$found = panmotors_find_block( (int) get_option( 'page_on_front' ), $metadata['name'] );
	if ( $found && ! empty( $found['attrs']['data'] ) ) {
		$metadata['example'] = array(
			'viewportWidth' => 1440,
			'attributes'    => array(
				'mode' => 'preview',
				'data' => $found['attrs']['data'],
			),
		);
	}
	return $metadata;
}
add_filter( 'block_type_metadata', 'panmotors_block_examples' );

/**
 * Find the first block of a type in a post, looking inside synced patterns and inner blocks.
 * Hidden blocks (Hide on the block toolbar) are skipped.
 *
 * @param int    $post_id Post ID.
 * @param string $name    Block name, e.g. 'pm/hero'.
 * @return array|null Parsed block.
 */
function panmotors_find_block( $post_id, $name ) {
	$post = $post_id ? get_post( $post_id ) : null;
	if ( ! $post || ! has_blocks( $post->post_content ) ) {
		return null;
	}
	$walk = static function ( $blocks, $depth ) use ( &$walk, $name ) {
		foreach ( $blocks as $block ) {
			if ( false === ( $block['attrs']['metadata']['blockVisibility'] ?? null ) ) {
				continue;
			}
			if ( $name === $block['blockName'] ) {
				return $block;
			}
			if ( 'core/block' === $block['blockName'] && ! empty( $block['attrs']['ref'] ) && $depth < 3 ) {
				$ref = get_post( (int) $block['attrs']['ref'] );
				if ( $ref && 'publish' === $ref->post_status ) {
					$hit = $walk( parse_blocks( $ref->post_content ), $depth + 1 );
					if ( $hit ) {
						return $hit;
					}
				}
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				$hit = $walk( $block['innerBlocks'], $depth );
				if ( $hit ) {
					return $hit;
				}
			}
		}
		return null;
	};
	return $walk( parse_blocks( $post->post_content ), 0 );
}

/**
 * Raw saved value of one field of a parsed ACF block, outside its render (for <head>: the hero
 * poster preload, the page description). Simple fields only: an image ID or a line of text.
 *
 * @param array|null $block Parsed block from panmotors_find_block().
 * @param string     $name  Field name.
 * @return mixed Null when missing.
 */
function panmotors_block_field( $block, $name ) {
	$data = $block['attrs']['data'] ?? array();
	if ( array_key_exists( $name, $data ) ) {
		return $data[ $name ];
	}
	// Data saved by field key.
	$key = $data[ '_' . $name ] ?? '';
	return $key && array_key_exists( $key, $data ) ? $data[ $key ] : null;
}

/**
 * Render a section view for a block. Called from each blocks/<name>/render.php.
 *
 * Front end: prints the view and loads its JS module only when it printed something (the
 * behaviour of the old section renderer). Editor preview: no module, and an empty section shows
 * a placeholder so the client can still select the block.
 *
 * @param string $part       Template part, e.g. 'template-parts/sections/values'.
 * @param string $module     JS module name, or ''.
 * @param array  $args       View arguments.
 * @param bool   $is_preview Editor preview.
 * @param string $empty_text Placeholder text for an empty block in the editor.
 */
function panmotors_render_block( $part, $module, $args, $is_preview, $empty_text = '' ) {
	$args['preview'] = (bool) $is_preview;
	ob_start();
	get_template_part( $part, null, $args );
	$html = trim( (string) ob_get_clean() );

	if ( '' === $html ) {
		if ( $is_preview ) {
			printf( '<div class="pm-block-empty">%s</div>', esc_html( $empty_text ? $empty_text : __( 'Nothing to show yet. Fill in this block in the sidebar.', 'panmotors' ) ) );
		}
		return;
	}

	echo $html . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in the template part.

	if ( $module && ! $is_preview ) {
		panmotors_use_module( $module );
	}
}

/**
 * A pm/* block with empty data (pm/marquee has no fields; any block freshly inserted from the
 * inserter or a pattern) makes ACF 6.8 read a null array key while rendering it (a PHP 8.5
 * deprecation notice in the log). A placeholder entry that is not a field avoids that; nothing
 * reads it.
 *
 * @param array $block Parsed block.
 * @return array
 */
function panmotors_fieldless_block_data( $block ) {
	if ( 0 === strpos( (string) $block['blockName'], 'pm/' ) && empty( $block['attrs']['data'] ) ) {
		$block['attrs']['data'] = array( 'pm' => 1 );
	}
	return $block;
}
add_filter( 'render_block_data', 'panmotors_fieldless_block_data' );

/**
 * A hidden block (Hide on the block toolbar, WordPress 6.9+) is not rendered at all, so its
 * JS module is not loaded either. Core would print nothing for it anyway.
 *
 * @param string|null $pre_render Short-circuit value.
 * @param array       $block      Parsed block.
 * @return string|null
 */
function panmotors_skip_hidden_block( $pre_render, $block ) {
	if ( false === ( $block['attrs']['metadata']['blockVisibility'] ?? null ) ) {
		return '';
	}
	return $pre_render;
}
add_filter( 'pre_render_block', 'panmotors_skip_hidden_block', 10, 2 );

/**
 * Allowed blocks: every pm/* block and the core text blocks. Nothing else from core. An event's
 * story: the text blocks of PANMOTORS_EVENT_BLOCKS.
 *
 * @param bool|string[]           $allowed Allowed blocks.
 * @param WP_Block_Editor_Context $context Editor context.
 * @return bool|string[]
 */
function panmotors_allowed_blocks( $allowed, $context ) {
	// An event's story: text blocks only (inc/events.php).
	if ( ! empty( $context->post ) && 'pm_event' === $context->post->post_type ) {
		return PANMOTORS_EVENT_BLOCKS;
	}
	if ( ! empty( $context->post ) && ! in_array( $context->post->post_type, array( 'page', 'wp_block' ), true ) ) {
		return $allowed;
	}
	$pm = array_values(
		array_filter(
			array_keys( WP_Block_Type_Registry::get_instance()->get_all_registered() ),
			static fn( $name ) => 0 === strpos( $name, 'pm/' )
		)
	);
	return array_merge( $pm, PANMOTORS_CORE_BLOCKS );
}
add_filter( 'allowed_block_types_all', 'panmotors_allowed_blocks', 10, 2 );

/**
 * Editor settings: no Openverse, no code editor for the client, no remote or core patterns.
 *
 * @param array $settings Editor settings.
 * @return array
 */
function panmotors_editor_settings( $settings ) {
	$settings['enableOpenverseMediaCategory'] = false;
	if ( ! current_user_can( 'manage_options' ) ) {
		$settings['codeEditingEnabled'] = false;
	}
	return $settings;
}
add_filter( 'block_editor_settings_all', 'panmotors_editor_settings' );
add_filter( 'should_load_remote_block_patterns', '__return_false' );
remove_action( 'enqueue_block_editor_assets', 'wp_enqueue_editor_block_directory_assets' );

/**
 * No core patterns, no block templates (a classic theme with page content in blocks).
 */
function panmotors_block_supports() {
	remove_theme_support( 'core-block-patterns' );
	remove_theme_support( 'block-templates' );
}
add_action( 'after_setup_theme', 'panmotors_block_supports', 20 );

/**
 * Pattern category for the theme's patterns.
 */
function panmotors_pattern_category() {
	register_block_pattern_category( 'panmotors', array( 'label' => __( 'Pan Motors', 'panmotors' ) ) );
}
add_action( 'init', 'panmotors_pattern_category' );

/**
 * Front-end styles, fonts and the editor stylesheet inside the editor canvas (iframe).
 * enqueue_block_assets also runs on the front end, where main.css is already enqueued.
 */
function panmotors_editor_canvas_assets() {
	if ( ! is_admin() ) {
		return;
	}
	$css = 'assets/css/main.css';
	wp_enqueue_style( 'pm-main', PANMOTORS_URI . '/' . $css, array(), panmotors_asset_version( $css ) );
	$editor = 'assets/css/editor.css';
	wp_enqueue_style( 'pm-editor', PANMOTORS_URI . '/' . $editor, array( 'pm-main' ), panmotors_asset_version( $editor ) );
}
add_action( 'enqueue_block_assets', 'panmotors_editor_canvas_assets' );

/**
 * Editor script: limits text formats and block styles to what the design has.
 */
function panmotors_editor_script() {
	$js = 'assets/js/editor.js';
	wp_enqueue_script( 'pm-editor', PANMOTORS_URI . '/' . $js, array( 'wp-blocks', 'wp-rich-text', 'wp-data', 'wp-dom-ready' ), panmotors_asset_version( $js ), true );
}
add_action( 'enqueue_block_editor_assets', 'panmotors_editor_script' );

/**
 * The front end keeps the styles it had before theme.json (docs/migration-blocks.md §4): this
 * theme.json holds editor settings only. Core drops the classic-theme block styles once a theme
 * has a theme.json, so they are enqueued here.
 */
function panmotors_front_block_styles() {
	wp_enqueue_style( 'classic-theme-styles' );
}
// Same order as core: emoji styles, block library, classic theme styles, global styles, then
// the theme's own stylesheet (priority 10).
foreach ( array( 'wp_enqueue_emoji_styles', 'wp_common_block_scripts_and_styles', 'wp_enqueue_classic_theme_styles', 'wp_enqueue_global_styles' ) as $panmotors_hook ) {
	if ( remove_action( 'wp_enqueue_scripts', $panmotors_hook ) ) {
		add_action( 'wp_enqueue_scripts', 'wp_enqueue_classic_theme_styles' === $panmotors_hook ? 'panmotors_front_block_styles' : $panmotors_hook, 9 );
	}
}
unset( $panmotors_hook );

/**
 * Global styles as core prints them for a classic theme without theme.json: variables, presets
 * and base layout styles only. With a theme.json core would add root alignment and block-gap
 * rules for block themes (.wp-site-blocks, .is-layout-*), which this site never uses.
 */
function panmotors_classic_global_styles() {
	$styles = wp_styles();
	if ( empty( $styles->registered['global-styles'] ) ) {
		return;
	}
	$tree    = WP_Theme_JSON_Resolver::resolve_theme_file_uris( WP_Theme_JSON_Resolver::get_merged_data() );
	$origins = array( 'default', 'theme', 'custom' );
	$options = array( 'base_layout_styles' => true );

	$styles->registered['global-styles']->extra['after'] = array(
		$tree->get_stylesheet( array( 'variables' ), $origins, $options ) . $tree->get_stylesheet( array( 'styles', 'presets' ), $origins, $options ),
	);
}
add_action( 'wp_enqueue_scripts', 'panmotors_classic_global_styles', 20 );
add_action( 'wp_footer', 'panmotors_classic_global_styles', 2 ); // Classic themes print global styles late (WP 6.9+).

/**
 * Embeds from other providers (pasted into the code editor, or older content) print as a plain
 * link instead of a third-party player. So does an embed WordPress cannot load: Instagram has no
 * oEmbed provider in core without an Instagram/Meta oEmbed plugin, and a removed video returns
 * nothing. The link keeps the embed's figure, so it sits in the text column.
 *
 * @param string $html  Rendered block.
 * @param array  $block Parsed block.
 * @return string
 */
function panmotors_embed_providers( $html, $block ) {
	if ( 'core/embed' !== $block['blockName'] ) {
		return $html;
	}
	$url  = (string) ( $block['attrs']['url'] ?? '' );
	$host = preg_replace( '/^www\./', '', (string) wp_parse_url( $url, PHP_URL_HOST ) );
	$link = $url ? '<p><a href="' . esc_url( $url ) . '">' . esc_html( $url ) . '</a></p>' : '';
	foreach ( PANMOTORS_EMBED_HOSTS as $allowed ) {
		if ( $host === $allowed || str_ends_with( $host, '.' . $allowed ) ) {
			// Not loaded: the wrapper still holds the bare URL.
			if ( $url && false === strpos( $html, '<iframe' ) && false === strpos( $html, '<blockquote' ) ) {
				return preg_replace( '#(<div class="wp-block-embed__wrapper">).*?(</div>)#s', '$1' . $link . '$2', $html, 1 );
			}
			return $html;
		}
	}
	return $link;
}
add_filter( 'render_block', 'panmotors_embed_providers', 10, 2 );

/**
 * Print the current page's blocks. Used by front-page.php and page.php for pages built from pm/*
 * blocks.
 *
 * The pm/* sections render outside the_content, as the section templates did before D11: their
 * images keep the attributes WordPress gives template images, and their text is printed exactly
 * as typed. Everything else (core text blocks, embeds, shortcodes, plugins that filter the
 * content) goes through the normal the_content pipeline, once for the whole page. The sections
 * wait in HTML comment placeholders, which the content filters leave alone, and are put back
 * after.
 */
function panmotors_the_blocks() {
	$sections = array();
	$content  = '';
	foreach ( parse_blocks( (string) get_the_content() ) as $block ) {
		// The blank lines between blocks in the saved content are not printed.
		if ( null === $block['blockName'] && '' === trim( $block['innerHTML'] ) ) {
			continue;
		}
		if ( panmotors_is_section_block( $block ) ) {
			$placeholder              = '<!--pm-section-' . count( $sections ) . '-->';
			$sections[ $placeholder ] = render_block( $block );
			$content                 .= $placeholder;
			if ( '' !== trim( $sections[ $placeholder ] ) ) {
				$tone = panmotors_html_tone( $sections[ $placeholder ] );
			}
		} else {
			$content .= serialize_block( $block );
			// Core text blocks sit on the dark page. Hidden ones print nothing.
			if ( false !== ( $block['attrs']['metadata']['blockVisibility'] ?? null ) ) {
				$tone = 'dark';
			}
		}
	}
	if ( isset( $tone ) ) {
		panmotors_last_block_tone( $tone );
	}

	// Block content never gets automatic paragraphs (do_blocks() skips them the same way); the
	// placeholders alone are not recognised as blocks, so wpautop is taken off for this call.
	$autop = has_filter( 'the_content', 'wpautop' );
	if ( false !== $autop ) {
		remove_filter( 'the_content', 'wpautop', $autop );
	}
	$html = apply_filters( 'the_content', $content ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's filter, applied to page content.
	if ( false !== $autop ) {
		add_filter( 'the_content', 'wpautop', $autop );
	}

	echo strtr( $html, $sections ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Rendered blocks and filtered content.
}

/**
 * Whether a top-level block is a section: a pm/* block, or a synced pattern that holds one.
 *
 * @param array $block Parsed block.
 * @return bool
 */
function panmotors_is_section_block( $block ) {
	if ( 0 === strpos( (string) $block['blockName'], 'pm/' ) ) {
		return true;
	}
	if ( 'core/block' === $block['blockName'] && ! empty( $block['attrs']['ref'] ) ) {
		return false !== strpos( (string) get_post_field( 'post_content', (int) $block['attrs']['ref'] ), '<!-- wp:pm/' );
	}
	return false;
}

/**
 * Background of the last block printed on the page, for the footer's Auto style (inner-pages
 * §2.2). Set by panmotors_the_blocks().
 *
 * @param string|null $tone Set the tone ('light' or 'dark'); null to read it.
 * @return string '' until a page's blocks have printed.
 */
function panmotors_last_block_tone( $tone = null ) {
	static $last = '';
	if ( null !== $tone ) {
		$last = $tone;
	}
	return $last;
}

/**
 * Background of a rendered section: 'light' when its outer element is a paper section (class
 * pm-light, or the About block with its scroll fade, which ends on paper), else 'dark'.
 *
 * @param string $html Rendered block.
 * @return string
 */
function panmotors_html_tone( $html ) {
	$tag = preg_match( '/^\s*<[a-z][^>]*>/i', $html, $m ) ? $m[0] : '';
	return ( preg_match( '/\bclass="[^"]*\bpm-light\b/', $tag ) || false !== strpos( $tag, 'data-heritage-fade' ) ) ? 'light' : 'dark';
}

/**
 * Footer style of the current page: the page's Footer style setting, or for Auto the background
 * of the last visible block. Pages without blocks (legal pages, 404) keep the light footer.
 *
 * @return string 'light' or 'dark'.
 */
function panmotors_footer_tone() {
	$style = is_page() ? (string) panmotors_field( 'footer_style', get_queried_object_id(), 'auto' ) : 'auto';
	if ( in_array( $style, array( 'light', 'dark' ), true ) ) {
		return $style;
	}
	$tone = panmotors_last_block_tone();
	return $tone ? $tone : 'light';
}

/**
 * A block field's value, or the field's default when this block was saved before the field
 * existed (its data has no entry for it). A field the client emptied stays empty. For fields
 * added to blocks already on the site, so they show without editing every page.
 *
 * @param array  $block Block passed to render.php.
 * @param string $name  Field name, e.g. 'about_notice'.
 * @return mixed
 */
function panmotors_block_value( $block, $name ) {
	$value = get_field( $name );
	if ( null !== $value && false !== $value && '' !== $value ) {
		return $value;
	}
	$data  = (array) ( $block['data'] ?? array() );
	$field = acf_get_field( 'field_pm_' . $name );
	if ( $field && ! array_key_exists( $name, $data ) && ! array_key_exists( $field['key'], $data ) ) {
		return $field['default_value'] ?? $value;
	}
	return $value;
}

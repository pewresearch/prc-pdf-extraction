<?php
/**
 * Content for Agents integration.
 *
 * Serves topline posts as Markdown, enriches their frontmatter with extraction
 * metadata, links a PDF's parent document to its extraction, and keeps the
 * parent-based routes fresh.
 *
 * @package PRC\Platform\PDF_Extraction
 */

namespace PRC\Platform\PDF_Extraction;

use Content_For_Agents\Markdown_Cache_Invalidator;

/**
 * Connects prc-pdf-extraction with Content for Agents.
 */
class Content_For_Agents_Integration {

	/**
	 * Metadata exposed in extraction Markdown.
	 *
	 * @var string[]
	 */
	const DOCUMENT_META_KEYS = array(
		'_extracted_text_plain',
		'_ocr_provider_used',
		'_ocr_confidence_score',
		'_extraction_date',
		'_pdf_source_url',
	);

	/**
	 * Constructor.
	 *
	 * @param Loader $loader Loader instance.
	 */
	public function __construct( $loader ) {
		$loader->add_action( 'init', $this, 'register_post_type_support', 10 );
		$loader->add_filter( 'content_for_agents_frontmatter', $this, 'enrich_frontmatter', 10, 2 );
		$loader->add_filter( 'content_for_agents_frontmatter', $this, 'add_extraction_to_frontmatter', 10, 2 );
		$loader->add_action( 'pre_post_update', $this, 'purge_routes' );
		$loader->add_action( 'before_delete_post', $this, 'purge_routes' );
		$loader->add_action( 'save_post', $this, 'purge_routes' );
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			$loader->add_action( $hook, $this, 'extraction_meta_changed', 10, 3 );
		}
	}

	/**
	 * Declare Content for Agents support for the topline post type.
	 *
	 * Enables Markdown URLs, content negotiation, and discovery link tags for
	 * topline posts.
	 *
	 * @hook init
	 */
	public function register_post_type_support() {
		add_post_type_support( Content_Type::get_post_type(), 'content-for-agents' );
	}

	/**
	 * Enrich frontmatter with topline extraction metadata.
	 *
	 * Adds OCR provider, confidence, extraction date, and source information
	 * to the YAML frontmatter for topline posts. Also links back to the
	 * parent article.
	 *
	 * @hook content_for_agents_frontmatter
	 *
	 * @param array    $data Frontmatter data array.
	 * @param \WP_Post $post The post being converted.
	 * @return array
	 */
	public function enrich_frontmatter( $data, $post ) {
		if ( Content_Type::get_post_type() !== $post->post_type ) {
			return $data;
		}

		$provider   = get_post_meta( $post->ID, '_ocr_provider_used', true );
		$confidence = get_post_meta( $post->ID, '_ocr_confidence_score', true );
		$date       = get_post_meta( $post->ID, '_extraction_date', true );
		$source_url = get_post_meta( $post->ID, '_pdf_source_url', true );

		if ( ! empty( $provider ) ) {
			$data['ocr_provider'] = $provider;
		}

		if ( is_numeric( $confidence ) && '' !== $confidence ) {
			$data['ocr_confidence'] = round( (float) $confidence * 100, 2 ) . '%';
		}

		if ( ! empty( $date ) ) {
			$data['extraction_date'] = $date;
		}

		if ( ! empty( $source_url ) ) {
			$data['source_url'] = $source_url;
		}

		if ( $post->post_parent ) {
			$parent_permalink = get_permalink( $post->post_parent );
			if ( $parent_permalink ) {
				$data['parent_article'] = $parent_permalink;
			}
		}

		return $data;
	}

	/**
	 * Add the extraction URL when a published extraction exists.
	 *
	 * @hook content_for_agents_frontmatter
	 *
	 * @param array<string, mixed> $data Frontmatter data.
	 * @param \WP_Post             $post Post being converted.
	 * @return array<string, mixed>
	 */
	public function add_extraction_to_frontmatter( array $data, \WP_Post $post ): array {
		$permalink = get_permalink( $post );
		if ( ! is_string( $permalink ) || '' === $permalink ) {
			return $data;
		}

		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.get_posts_get_posts -- Query is limited to one ID and keeps filters enabled.
		$extraction_ids = get_posts(
			array(
				'post_type'        => Content_Type::get_post_type(),
				'post_parent'      => $post->ID,
				'numberposts'      => 1,
				'post_status'      => 'publish',
				'fields'           => 'ids',
				'suppress_filters' => false,
			)
		);

		if ( empty( $extraction_ids ) ) {
			return $data;
		}

		$url_slug          = Content_Type::get_url_slug();
		$data[ $url_slug ] = untrailingslashit( $permalink ) . '/' . $url_slug;

		return $data;
	}

	/**
	 * Invalidate routes when metadata exposed in extraction Markdown changes.
	 *
	 * @hook added_post_meta
	 * @hook updated_post_meta
	 * @hook deleted_post_meta
	 *
	 * @param mixed  $meta_id Metadata row ID or IDs.
	 * @param int    $post_id Post ID.
	 * @param string $key     Metadata key.
	 */
	public function extraction_meta_changed( $meta_id, int $post_id, string $key ): void {
		unset( $meta_id );
		if ( in_array( $key, self::DOCUMENT_META_KEYS, true ) ) {
			$this->purge_routes( $post_id );
		}
	}

	/**
	 * Purge the extraction and text routes belonging to a PDF parent.
	 *
	 * @hook pre_post_update
	 * @hook before_delete_post
	 * @hook save_post
	 *
	 * @param int $post_id Changed post ID.
	 */
	public function purge_routes( int $post_id ): void {
		if ( wp_is_post_revision( $post_id ) ) {
			return;
		}

		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return;
		}

		if ( Content_Type::get_post_type() === $post->post_type ) {
			Markdown_Cache_Invalidator::invalidate_post( $post_id );
			$parent_id = (int) $post->post_parent;
		} else {
			// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.get_posts_get_posts -- Query is limited to one ID and keeps filters enabled.
			$children = get_posts(
				array(
					'post_type'        => Content_Type::get_post_type(),
					'post_parent'      => $post_id,
					'post_status'      => 'any',
					'numberposts'      => 1,
					'fields'           => 'ids',
					'suppress_filters' => false,
				)
			);
			if ( $children ) {
				Markdown_Cache_Invalidator::invalidate_post( (int) $children[0] );
			}
			$parent_id = $children ? $post_id : 0;
		}

		if ( 0 === $parent_id ) {
			return;
		}

		$url = get_permalink( $parent_id );
		if ( ! is_string( $url ) || '' === $url ) {
			return;
		}

		foreach ( array( Content_Type::get_url_slug(), 'text' ) as $suffix ) {
			$route = trailingslashit( $url ) . $suffix;
			wpvip_purge_edge_cache_for_url( $route );
			wpvip_purge_edge_cache_for_url( trailingslashit( $route ) );
		}
	}
}

<?php
/**
 * Keeps each playlist's video stats in post meta.
 *
 * `yt_video_count` and `last_video_added` are recalculated whenever a linked
 * video is saved, moved, trashed or deleted, so templates and queries can read
 * them like any other meta.
 *
 * @package JRContentCore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Priority 20 runs after core has invalidated its post query cache.
add_action( 'save_post_playlist', 'jr_content_core_refresh_playlist_stats', 20 );
add_action( 'save_post_video', 'jr_content_core_refresh_stats_for_video', 20 );
add_action( 'update_post_meta', 'jr_content_core_refresh_stats_on_relink', 20, 3 );
add_action( 'delete_post_meta', 'jr_content_core_refresh_stats_on_relink', 20, 3 );
add_action( 'added_post_meta', 'jr_content_core_refresh_stats_on_relink', 20, 3 );
add_action( 'updated_post_meta', 'jr_content_core_refresh_stats_on_relink', 20, 3 );
add_action( 'deleted_post_meta', 'jr_content_core_refresh_stats_on_relink', 20, 3 );

add_action( 'jr_content_core_backfill_playlist_stats', 'jr_content_core_backfill_playlist_stats' );

/**
 * Recalculates and stores the stats for one playlist.
 *
 * A playlist without videos uses its own date, so ordering by
 * `last_video_added` never drops it from a query.
 *
 * @param int $playlist_id Playlist post ID.
 */
function jr_content_core_refresh_playlist_stats( $playlist_id ) {
	if ( 'playlist' !== get_post_type( $playlist_id ) ) {
		return;
	}

	$query = new WP_Query(
		array(
			'post_type'      => 'video',
			'post_status'    => 'publish',
			'posts_per_page' => 1,
			'orderby'        => 'date',
			'order'          => 'DESC',
			'fields'         => 'ids',
			'meta_query'     => array(
				array(
					'key'   => 'wp_playlist_id',
					'value' => $playlist_id,
				),
			),
		)
	);

	$dated_post_id = $query->posts ? $query->posts[0] : $playlist_id;

	update_post_meta( $playlist_id, 'yt_video_count', (int) $query->found_posts );
	update_post_meta( $playlist_id, 'last_video_added', get_post_field( 'post_date', $dated_post_id ) );
}

/**
 * Refreshes the playlist a video belongs to after the video is saved.
 *
 * @param int $video_id Video post ID.
 */
function jr_content_core_refresh_stats_for_video( $video_id ) {
	jr_content_core_refresh_playlist_stats( (int) get_post_meta( $video_id, 'wp_playlist_id', true ) );
}

/**
 * Refreshes both the old and new playlist when a video's link changes.
 *
 * Runs before the change to note the old playlist, then again after it.
 *
 * @param int|int[] $meta_id  Unused.
 * @param int       $video_id Video post ID.
 * @param string    $meta_key Meta key being changed.
 */
function jr_content_core_refresh_stats_on_relink( $meta_id, $video_id, $meta_key ) {
	static $previous = array();

	if ( 'wp_playlist_id' !== $meta_key || 'video' !== get_post_type( $video_id ) ) {
		return;
	}

	$current = (int) get_post_meta( $video_id, 'wp_playlist_id', true );

	if ( in_array( current_action(), array( 'update_post_meta', 'delete_post_meta' ), true ) ) {
		$previous[ $video_id ] = $current;
		return;
	}

	$affected = array_unique( array_filter( array( $previous[ $video_id ] ?? 0, $current ) ) );
	unset( $previous[ $video_id ] );

	array_map( 'jr_content_core_refresh_playlist_stats', $affected );
}

/**
 * Queues the backfill for playlists that predate the stats.
 */
function jr_content_core_schedule_playlist_stats_backfill() {
	wp_schedule_single_event( time(), 'jr_content_core_backfill_playlist_stats' );
}

/**
 * Fills in missing stats, newest playlists first, 50 per cron run.
 */
function jr_content_core_backfill_playlist_stats() {
	$batch_size   = 50;
	$playlist_ids = get_posts(
		array(
			'post_type'      => 'playlist',
			'post_status'    => 'any',
			'posts_per_page' => $batch_size,
			'fields'         => 'ids',
			'meta_query'     => array(
				array(
					'key'     => 'last_video_added',
					'compare' => 'NOT EXISTS',
				),
			),
		)
	);

	if ( count( $playlist_ids ) === $batch_size ) {
		jr_content_core_schedule_playlist_stats_backfill();
	}

	array_map( 'jr_content_core_refresh_playlist_stats', $playlist_ids );
}

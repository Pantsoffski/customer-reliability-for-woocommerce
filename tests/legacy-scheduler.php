<?php
/**
 * Exercise the legacy Action Scheduler posts datastore with WooCommerce inactive.
 */

require __DIR__ . '/bootstrap.php';

const CRW_TEST_LEGACY_HOOK = 'crw_wc_index_tick';
const CRW_TEST_LEGACY_GROUP = 'crw_wc_index';

$phase = $args[0] ?? '';
$path = '/tmp/crw-b-legacy-' . get_current_blog_id() . '.json';
crw_assert( ! defined( 'WC_VERSION' ), 'WooCommerce is inactive for the legacy-store test' );

if ( 'seed' === $phase ) {
	crw_case( 'legacy scheduler fixtures with native posts, taxonomy and logs', function () use ( $path ): void {
		register_post_type( 'scheduled-action', array( 'public' => false ) );
		register_taxonomy( 'action-group', 'scheduled-action', array( 'public' => false ) );

		$add = static function ( string $hook, string $group, string $status ): array {
			$id = wp_insert_post( array( 'post_type' => 'scheduled-action', 'post_title' => $hook, 'post_status' => $status ), true );
			crw_assert( is_int( $id ) && $id > 0, 'scheduled-action post created' );
			crw_assert( ! is_wp_error( wp_set_object_terms( $id, $group, 'action-group' ) ), 'scheduler group assigned' );
			$log = wp_insert_comment( array( 'comment_post_ID' => $id, 'comment_type' => 'action_log', 'comment_content' => 'Synthetic scheduler log.' ) );
			crw_assert( $log > 0, 'scheduler log created' );
			return array( 'post' => $id, 'log' => $log );
		};

		$fixture = array(
			'own' => array(
				$add( CRW_TEST_LEGACY_HOOK, CRW_TEST_LEGACY_GROUP, 'publish' ),
				$add( CRW_TEST_LEGACY_HOOK, CRW_TEST_LEGACY_GROUP, 'pending' ),
			),
			'foreign' => array(
				$add( 'unrelated_action', CRW_TEST_LEGACY_GROUP, 'publish' ),
				$add( CRW_TEST_LEGACY_HOOK, 'unrelated_action_group', 'publish' ),
			),
		);
		file_put_contents( $path, wp_json_encode( $fixture ) );
	} );
} elseif ( 'after' === $phase ) {
	crw_case( 'uninstall removes only CRW legacy scheduler posts and logs', function () use ( $path ): void {
		$fixture = json_decode( file_get_contents( $path ), true, 512, JSON_THROW_ON_ERROR );
		foreach ( $fixture['own'] as $record ) {
			crw_same( null, get_post( $record['post'] ), 'own action post removed' );
			crw_same( null, get_comment( $record['log'] ), 'own action log removed' );
		}
		foreach ( $fixture['foreign'] as $record ) {
			crw_assert( get_post( $record['post'] ), 'unrelated action preserved' );
			crw_assert( get_comment( $record['log'] ), 'unrelated log preserved' );
		}
	} );
} else {
	throw new RuntimeException( 'Unknown legacy scheduler test phase.' );
}
crw_done();

<?php
/**
 * Verify that a different PHP process resumes the persisted worker checkpoint.
 */

use CustomerReliabilityForWooCommerce\Index;
use CustomerReliabilityForWooCommerce\Worker;

require __DIR__ . '/bootstrap.php';

$phase = $args[0] ?? '';
$path = '/tmp/crw-b-resume-' . get_current_blog_id() . '.json';

if ( 'interrupt' === $phase ) {
	crw_case( 'historical checkpoint survives the lifetime of a PHP process', function () use ( $path ): void {
		for ( $i = 0; $i < 6; ++$i ) {
			crw_order( array( 'billing' => array( 'email' => "resume-$i@example.invalid" ) ) );
		}
		Worker::rebuild();
		crw_assert( Worker::tick( 2 ), 'bounded worker started' );
		$progress = Worker::status();
		crw_assert( ! $progress['complete'] && $progress['cursor'] > 0 && $progress['cursor'] < $progress['high_water'], 'checkpoint is partial and resumable' );
		file_put_contents( $path, wp_json_encode( $progress ) );
	} );
} elseif ( 'continue' === $phase ) {
	crw_case( 'different process resumes the same generation and indexes new arrivals', function () use ( $path ): void {
		$saved = json_decode( file_get_contents( $path ), true, 512, JSON_THROW_ON_ERROR );
		$current = Worker::status();
		crw_same( $saved['cursor'], $current['cursor'], 'durable cursor' );
		crw_same( $saved['generation'], $current['generation'], 'durable generation' );
		$added = crw_order( array( 'billing' => array( 'email' => 'after-checkpoint@example.invalid' ) ) );
		crw_assert( $added->get_id() > $current['high_water'], 'order arrived after the recorded upper bound' );
		crw_drain( 7, 400 );
		crw_same( $saved['generation'], Worker::status()['generation'], 'worker continued without a restart' );
		crw_same( Index::READY, (int) Index::projection( $added->get_id() )['phase'], 'new arrival was processed in the same pass' );
	} );
} else {
	throw new RuntimeException( 'Unknown cross-process resume test phase.' );
}
crw_done();

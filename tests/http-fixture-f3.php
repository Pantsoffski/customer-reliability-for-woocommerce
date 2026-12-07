<?php
/** Local test extension. Never included in the release. */

if ( ! defined( 'DB_NAME' ) || 'crw_b' !== DB_NAME || '1' !== getenv( 'CRW_TEST_LOCAL' ) ) {
	return;
}

add_action(
	'custrefo_register_event_categories_v1',
	static function (): void {
		$mode = get_option( 'crw_f3_extension', 'off' );
		if ( 'off' === $mode ) {
			return;
		}
		$type = array( 'label' => 'Synthetic handover issue', 'help' => 'Local fixture category.', 'tone' => 'amber', 'icon' => 'flag', 'active' => 'inactive' !== $mode );
		$registry = CustomerReliabilityForWooCommerce\EventCategories::class;
		$meaning = 'conflict' === $mode ? 'completely_different' : 'handover_v1';
		$GLOBALS['crw_f3_registered'] = array(
			$registry::register( 'f3-lab', 'f3-lab:handover', $meaning, $type ),
			$registry::register( 'f3-lab', 'f3-lab:handover', $meaning, $type ),
			$registry::register( 'f3-lab', 'failed_delivery', $meaning, $type ),
			$registry::register( 'f3-lab', 'f3-lab:invalid', $meaning, array_replace( $type, array( 'icon' => '<svg>', 'tone' => 'url(remote)' ) ) ),
		);
	}
);

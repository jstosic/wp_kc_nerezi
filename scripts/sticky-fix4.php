<?php
global $wpdb;
$miss = [ 'jb-straubel-js', 'harold-rosen-electrical-engineer-js', 'list-of-nikola-tesla-patents-js-2', 'rule-of-thirds-js-2' ];
$src  = json_decode( file_get_contents( '/tmp/sticky-slugs.json' ), true );
$ids  = get_option( 'sticky_posts' );
$report = [];
foreach ( $src as $s ) {
	if ( ! in_array( $s['slug'], $miss, true ) ) { continue; }
	$rows = $wpdb->get_results( $wpdb->prepare( "select ID, post_name, post_date from $wpdb->posts where post_date = %s and post_status != 'trash'", $s['date'] ) );
	if ( count( $rows ) === 1 ) {
		$ids[] = (int) $rows[0]->ID;
		$report[] = sprintf( 'MAPPED %s (%s) -> %d %s', $s['slug'], $s['date'], $rows[0]->ID, $rows[0]->post_name );
	} else {
		$report[] = sprintf( 'UNRESOLVED %s (%s) matches=%d', $s['slug'], $s['date'], count( $rows ) );
	}
}
update_option( 'sticky_posts', array_values( array_unique( array_map( 'intval', $ids ) ) ) );
echo implode( PHP_EOL, $report ) . PHP_EOL;
echo 'final sticky count: ' . count( get_option( 'sticky_posts' ) ) . PHP_EOL;

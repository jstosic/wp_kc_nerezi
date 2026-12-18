<?php
global $wpdb;
$file = $args[0] ?? '/tmp/sticky-slugs.json';
$src  = json_decode( file_get_contents( $file ), true );
if ( ! $src ) { WP_CLI::error( 'cannot read bundle' ); }
$slugs = array_values( array_filter( array_map( function ( $x ) { return $x['slug']; }, $src ) ) );
$in    = implode( ',', array_fill( 0, count( $slugs ), '%s' ) );
$rows  = $wpdb->get_results( $wpdb->prepare( "select ID, post_name from $wpdb->posts where post_name in ($in)", $slugs ) ); // phpcs:ignore
$by = [];
foreach ( $rows as $r ) { $by[ $r->post_name ][] = (int) $r->ID; }
$ids = []; $miss = [];
foreach ( $src as $s ) {
	if ( isset( $by[ $s['slug'] ] ) ) { $ids[] = $by[ $s['slug'] ][0]; }
	else { $miss[] = $s['slug']; }
}
$old = get_option( 'sticky_posts' );
update_option( 'sticky_posts', $ids );
echo 'old stickies: ' . count( (array) $old ) . ' | new stickies: ' . count( $ids ) . ' (source ' . count( $src ) . ')' . PHP_EOL;
if ( $miss ) { echo 'MISSING SLUGS: ' . implode( ', ', $miss ) . PHP_EOL; }

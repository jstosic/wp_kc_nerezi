<?php
$ids = get_option( 'sticky_posts' );
$ids = array_values( array_filter( array_map( 'intval', (array) $ids ) ) );
$out = [];
foreach ( $ids as $id ) {
	$p = get_post( $id );
	$out[] = [ 'id' => $id, 'slug' => $p ? $p->post_name : '', 'type' => $p ? $p->post_type : '', 'date' => $p ? $p->post_date : '' ];
}
if ( false === file_put_contents( '/tmp/sticky-slugs.json', json_encode( $out, JSON_UNESCAPED_UNICODE ) ) ) {
	WP_CLI::error( 'cannot write /tmp/sticky-slugs.json' );
}
echo 'stickies: ' . count( $ids ) . ' exported' . PHP_EOL;

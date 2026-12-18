<?php
/**
 * export-side.php — content exporter for syncwp.
 * Usage: wp eval-file export-side.php <ids-file.txt> <out.json>
 * Exports posts/pages/attachments listed in ids-file (one ID per line) with
 * meta + terms + author login, as JSON. Safe on both new_word and asusP5B.
 */
$ids_file = $args[0] ?? '';
$out      = $args[1] ?? '/tmp/syncwp-bundle.json';
if ( ! $ids_file || ! file_exists( $ids_file ) ) {
	WP_CLI::error( "ids file required: $ids_file" );
}
$skip_meta = [ '_edit_lock', '_edit_last', '_yoast_wpseo_primary_category', 'ctx_ps_security', '_bsf_post_type', '_wp_old_slug' ];
$ids       = array_filter( array_map( 'intval', file( $ids_file, FILE_IGNORE_NEW_LINES ) ) );
$out_arr   = [];
foreach ( $ids as $id ) {
	$p = get_post( $id, ARRAY_A );
	if ( ! $p || in_array( $p['post_type'], [ 'revision', 'nav_menu_item' ], true ) ) {
		continue;
	}
	$meta = [];
	foreach ( get_post_meta( $id ) as $k => $v ) {
		if ( in_array( $k, $skip_meta, true ) ) {
			continue;
		}
		foreach ( $v as $single ) {
			$meta[] = [ 'k' => $k, 'v' => $single ];
		}
	}
	$terms = [];
	foreach ( get_object_taxonomies( $p['post_type'] ) as $tax ) {
		foreach ( wp_get_object_terms( $id, $tax, [ 'fields' => 'names' ] ) as $tname ) {
			$terms[] = [ 'tax' => $tax, 'name' => $tname ];
		}
	}
	$user      = get_userdata( (int) $p['post_author'] );
	$out_arr[] = [
		'post'         => $p,
		'author_login' => $user ? $user->user_login : 'jovan',
		'meta'         => $meta,
		'terms'        => $terms,
	];
}
if ( false === file_put_contents( $out, json_encode( $out_arr, JSON_UNESCAPED_UNICODE ) ) ) {
	WP_CLI::error( "CANNOT WRITE $out (owner/permissions?)" );
}
echo 'exported ' . count( $out_arr ) . " -> $out\n";

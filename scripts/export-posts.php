<?php
/**
 * Run: wp eval-file export-posts.php <out.json>
 * Dumps the 20 agreed posts (rows + meta + terms) for transplant to ris.mk.
 */
$ids = [3831,3838,3847,3850,3853,3855,3858,3862,3864,3866,3868,3871,3874,3877,3880,3883,3887,3890,3893,3896];
$skip_meta = ['_edit_lock','_edit_last','_yoast_wpseo_primary_category','ctx_ps_security','_bsf_post_type','_wp_old_slug'];
$out = [];
foreach ( $ids as $id ) {
	$p = get_post( $id, ARRAY_A );
	if ( ! $p ) { fwrite( STDERR, "MISSING $id\n" ); continue; }
	$meta = [];
	foreach ( get_post_meta( $id ) as $k => $v ) {
		if ( in_array( $k, $skip_meta, true ) ) continue;
		$meta[ $k ] = $v[0]; // single values only in these posts
	}
	$terms = [];
	foreach ( get_object_taxonomies( $p['post_type'] ) as $tax ) {
		foreach ( wp_get_object_terms( $id, $tax, [ 'fields' => 'names' ] ) as $tname ) {
			$terms[] = [ 'tax' => $tax, 'name' => $tname ];
		}
	}
	$out[] = [ 'post' => $p, 'meta' => $meta, 'terms' => $terms ];
}
$file = $args[0] ?? '/tmp/posts20.json';
file_put_contents( $file, json_encode( $out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ) );
echo 'exported ' . count( $out ) . " posts -> $file\n";

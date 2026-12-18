<?php
/**
 * Run on NEW_WORD: wp eval-file insert-posts.php /tmp/posts20.json
 * Inserts the 20 posts from nerezi.ris.mk preserving exact dates/slug/status,
 * author -> user 1 (jovan), terms by name (creates only what's missing),
 * internal links rewritten to ris.mk. Skips any post whose slug or exact
 * post_date already exists. Prints a report; makes no other changes.
 */
if ( empty( $args[0] ) || ! file_exists( $args[0] ) ) {
	WP_CLI::error( 'usage: wp eval-file insert-posts.php <bundle.json>' );
}
$bundle = json_decode( file_get_contents( $args[0] ), true );
if ( ! $bundle ) {
	WP_CLI::error( 'bundle decode failed' );
}
$author  = 1;
$rewrite = function ( $text ) {
	$text = str_replace( [ 'https://nerezi.ris.mk/', 'http://nerezi.ris.mk/', 'https://nerezi.ris.mk', 'http://nerezi.ris.mk' ], 'https://ris.mk', $text );
	return $text;
};
$term_cache = [];
$report     = [];
foreach ( $bundle as $entry ) {
	$p = $entry['post'];
	// conflict guards
	if ( get_page_by_path( $p['post_name'], OBJECT, 'post' ) ) {
		$report[] = sprintf( 'SKIP %-4d slug-exists %s', $p['ID'], $p['post_name'] );
		continue;
	}
	$dupe = get_posts(
		[
			'post_type'   => 'any',
			'post_status' => 'any',
			'date_query'  => [ [ 'column' => 'post_date', 'after' => $p['post_date'], 'inclusive' => true ], [ 'column' => 'post_date', 'before' => $p['post_date'], 'inclusive' => true ] ],
			'number'      => 5,
			'fields'      => 'ids',
		]
	);
	if ( $dupe ) {
		$report[] = sprintf( 'SKIP %-4d date-exists(%s) -> posts %s', $p['ID'], $p['post_date'], implode( ',', $dupe ) );
		continue;
	}
	$postarr = [
		'post_type'            => 'post',
		'post_status'          => $p['post_status'],
		'post_author'          => $author,
		'post_date'            => $p['post_date'],
		'post_date_gmt'        => $p['post_date_gmt'],
		'post_modified'        => $p['post_modified'],
		'post_modified_gmt'    => $p['post_modified_gmt'],
		'post_name'            => $p['post_name'],
		'post_title'           => $p['post_title'],
		'post_content'         => $rewrite( $p['post_content'] ),
		'post_excerpt'         => $rewrite( $p['post_excerpt'] ),
		'menu_order'           => (int) $p['menu_order'],
		'comment_status'       => $p['comment_status'],
		'ping_status'          => $p['ping_status'],
		'to_ping'              => $p['to_ping'],
		'pinged'               => $p['pinged'],
		'import'               => true, // keep given dates verbatim
		'edit_date'            => true,
	];
	$new_id = wp_insert_post( $postarr, true );
	if ( is_wp_error( $new_id ) ) {
		$report[] = sprintf( 'FAIL %-4d %s', $p['ID'], $new_id->get_error_message() );
		continue;
	}
	foreach ( $entry['meta'] as $k => $v ) {
		update_post_meta( $new_id, $k, $v );
	}
	$tax_names = [];
	foreach ( $entry['terms'] as $t ) {
		$tax_names[ $t['tax'] ][] = $t['name'];
	}
	foreach ( $tax_names as $tax => $names ) {
		foreach ( $names as $name ) {
			$key = $tax . ':' . $name;
			if ( isset( $term_cache[ $key ] ) ) {
				continue;
			}
			$existing = term_exists( $name, $tax );
			if ( $existing ) {
				$term_cache[ $key ] = 'ok#' . $existing['term_id'];
			} else {
				$created            = wp_insert_term( $name, $tax );
				$term_cache[ $key ] = is_wp_error( $created ) ? 'ERR' : ( 'CREATED#' . $created['term_id'] );
			}
		}
		wp_set_object_terms( $new_id, $names, $tax );
	}
	$report[] = sprintf( 'OK   %-4d -> %-5d %s [%s]', $p['ID'], $new_id, $p['post_date'], $p['post_name'] );
}
echo implode( "\n", $report ) . "\n";
foreach ( $term_cache as $key => $state ) {
	if ( str_starts_with( $state, 'CREATED' ) || str_starts_with( $state, 'ERR' ) ) {
		echo "TERM $key => $state\n";
	}
}
WP_CLI::log( 'done. flush rewrites separately (wp rewrite flush).' );

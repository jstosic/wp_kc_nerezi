<?php
/**
 * insert-side.php — additive reconciling inserter for syncwp.
 * Usage: wp eval-file insert-side.php <bundle.json> <src_host> <dst_host> [type]
 *   type: any | content | attachment  (default any; orchestrator sends
 *   ATTACHMENT bundles first so thumbnails/parents remap cleanly)
 * Rules (idempotent — safe to re-run forever):
 *  - never modify/delete existing content; add only what's missing
 *  - missing check: attachments by _wp_attached_file; posts/pages by exact
 *    post_date OR slug => present => SKIP
 *  - authors by user_login; terms created by name when absent
 *  - dates/slug/status preserved (import + edit_date)
 *  - uploads URLs rewritten src_host -> dst_host (incl. /wordpress subdir
 *    form); guid rebuilt from local upload baseurl; parent/_thumbnail_id
 *    remapped via a persistent id-map file shared between runs
 * Output lines: OK|SKIP|FAIL <type> <old_id> <new_id> <info>
 */
list( $bundle_file, $src_host, $dst_host, $type ) = array_pad( $args ?? [], 4, '' );
$type  = $type ?: 'any';
if ( ! $bundle_file || ! file_exists( $bundle_file ) || ! $src_host || ! $dst_host ) {
	WP_CLI::error( 'usage: insert-side.php <bundle.json> <src_host> <dst_host> [type]' );
}
$bundle = json_decode( file_get_contents( $bundle_file ), true );
if ( ! is_array( $bundle ) ) {
	WP_CLI::error( 'bundle decode failed' );
}
$uploads        = wp_upload_dir();
$dst_upload_url = trailingslashit( $uploads['baseurl'] );
$url_map        = [
	"https://$src_host/wordpress/wp-content/uploads" => $dst_upload_url,
	"https://$src_host/wp-content/uploads"           => $dst_upload_url,
	"http://$src_host/wordpress/wp-content/uploads"  => $dst_upload_url,
	"http://$src_host/wp-content/uploads"            => $dst_upload_url,
];
$fix_urls = function ( $text ) use ( $url_map ) {
	return $text ? strtr( $text, $url_map ) : $text;
};
$user_map = [];
foreach ( get_users( [ 'number' => 1000 ] ) as $u ) {
	$user_map[ $u->user_login ] = $u->ID;
}
$map_file = '/tmp/syncwp-idmap.json';
$map      = file_exists( $map_file ) ? (array) json_decode( file_get_contents( $map_file ), true ) : [];
$term_cache = [];
$line = function ( $st, $t, $old, $new, $why ) {
	echo "$st $t $old $new $why\n";
};

foreach ( $bundle as $e ) {
	$p = $e['post'];
	$t = $p['post_type'];
	if ( 'any' !== $type && ( ( 'attachment' === $t ) !== ( 'attachment' === $type ) ) ) {
		continue;
	}
	$attached = '';
	if ( 'attachment' === $t ) {
		foreach ( $e['meta'] as $m ) {
			if ( '_wp_attached_file' === $m['k'] ) {
				$attached = $m['v'];
			}
		}
		if ( ! $attached || ! file_exists( $uploads['basedir'] . '/' . $attached ) ) {
			$line( 'SKIP', $t, $p['ID'], 0, 'file-missing' );
			continue;
		}
		$dupe = get_posts(
			[
				'post_type'   => 'attachment',
				'post_status' => 'any',
				'meta_key'    => '_wp_attached_file',
				'meta_value'  => $attached,
				'fields'      => 'ids',
				'number'      => 1,
			]
		);
		if ( $dupe ) {
			$map[ $p['ID'] ] = (int) $dupe[0];
			$line( 'SKIP', $t, $p['ID'], $dupe[0], 'file-present' );
			continue;
		}
	} else {
		if ( get_page_by_path( $p['post_name'], OBJECT, $t ) ) {
			$line( 'SKIP', $t, $p['ID'], 0, 'slug-exists' );
			continue;
		}
		$dupe = get_posts(
			[
				'post_type'   => [ 'post', 'page' ],
				'post_status' => 'any',
				'date_query'  => [
					[ 'column' => 'post_date', 'after' => $p['post_date'], 'inclusive' => true ],
					[ 'column' => 'post_date', 'before' => $p['post_date'], 'inclusive' => true ],
				],
				'fields'      => 'ids',
				'number'      => 1,
			]
		);
		if ( $dupe ) {
			$line( 'SKIP', $t, $p['ID'], 0, 'date-exists' );
			continue;
		}
	}
	$parent = empty( $p['post_parent'] ) ? 0 : (int) ( $map[ (int) $p['post_parent'] ] ?? 0 );
	$postarr = [
		'post_type'         => $t,
		'post_status'       => $p['post_status'],
		'post_author'       => $user_map[ $e['author_login'] ] ?? ( $user_map['jovan'] ?? 1 ),
		'post_date'         => $p['post_date'],
		'post_date_gmt'     => $p['post_date_gmt'],
		'post_modified'     => $p['post_modified'],
		'post_modified_gmt' => $p['post_modified_gmt'],
		'post_name'         => $p['post_name'],
		'post_title'        => $p['post_title'],
		'post_content'      => $fix_urls( $p['post_content'] ),
		'post_excerpt'      => $fix_urls( $p['post_excerpt'] ),
		'post_parent'       => $parent,
		'menu_order'        => (int) $p['menu_order'],
		'comment_status'    => $p['comment_status'],
		'ping_status'       => $p['ping_status'],
		'import'            => true,
		'edit_date'         => true,
	];
	if ( 'attachment' === $t ) {
		$postarr['post_mime_type'] = $p['post_mime_type'];
		$postarr['guid']           = $dst_upload_url . $attached;
	}
	$new_id = wp_insert_post( $postarr, true );
	if ( is_wp_error( $new_id ) ) {
		$line( 'FAIL', $t, $p['ID'], 0, $new_id->get_error_message() );
		continue;
	}
	$map[ (int) $p['ID'] ] = (int) $new_id;
	foreach ( $e['meta'] as $m ) {
		$k = $m['k'];
		if ( in_array( $k, [ '_wp_attached_file', '_wp_attachment_metadata' ], true ) ) {
			continue; // set below for attachments
		}
		if ( '_thumbnail_id' === $k ) {
			$mapped = $map[ (int) $m['v'] ] ?? 0;
			if ( $mapped ) {
				update_post_meta( $new_id, '_thumbnail_id', $mapped );
			}
			continue;
		}
		add_post_meta( $new_id, $k, $m['v'] );
	}
	if ( 'attachment' === $t ) {
		update_post_meta( $new_id, '_wp_attached_file', $attached );
		foreach ( $e['meta'] as $m ) {
			if ( '_wp_attachment_metadata' === $m['k'] ) {
				update_post_meta( $new_id, '_wp_attachment_metadata', $m['v'] );
			}
		}
	} else {
		$tax_names = [];
		foreach ( $e['terms'] as $t2 ) {
			$tax_names[ $t2['tax'] ][] = $t2['name'];
		}
		foreach ( $tax_names as $tax => $names ) {
			$names = array_values( array_unique( $names ) );
			foreach ( $names as $name ) {
				$key = $tax . ':' . $name;
				if ( isset( $term_cache[ $key ] ) ) {
					continue;
				}
				$existing           = term_exists( $name, $tax );
				$term_cache[ $key ] = $existing ? 'ok' : ( is_wp_error( wp_insert_term( $name, $tax ) ) ? 'ERR' : 'created' );
			}
			wp_set_object_terms( $new_id, $names, $tax );
		}
	}
	$line( 'OK', $t, $p['ID'], $new_id, $p['post_date'] );
}
file_put_contents( $map_file, json_encode( $map ) );
WP_CLI::log( sprintf( 'insert-side[%s] done, idmap size=%d', $type, count( $map ) ) );

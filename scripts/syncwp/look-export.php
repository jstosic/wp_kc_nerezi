<?php
/**
 * look-export.php — exports the PRIMARY site's look (theme + customizer mods
 * + widgets + nav menus) to JSON.
 * Usage: wp eval-file look-export.php <out.json>
 */
global $wpdb;
$out = $args[0] ?? '/tmp/syncwp-look.json';
$stylesheet = get_option( 'stylesheet' );
$opt_names  = array_merge(
	[ 'stylesheet', 'template', 'custom_logo', 'theme_mods_' . $stylesheet, 'sidebars_widgets' ],
	wp_list_pluck( $wpdb->get_results( "select option_name from $wpdb->options where option_name like 'widget\_%'" ), 'option_name' )
);
$options = [];
foreach ( $opt_names as $o ) {
	$v = get_option( $o );
	if ( false !== $v ) {
		$options[ $o ] = $v;
	}
}
$menus   = [];
$id2name = [];
foreach ( wp_get_nav_menus() as $mt ) {
	$id2name[ (int) $mt->term_id ] = $mt->name;
	$items = [];
	$pos   = 0;
	foreach ( (array) wp_get_nav_menu_items( $mt->term_id, [ 'output' => 'ARRAY_A', 'orderby' => 'menu_order', 'order' => 'ASC' ] ) as $it ) {
		$it   = (array) $it; // some WP versions hand back objects regardless of output arg
		$meta = [];
		foreach ( get_post_meta( $it['ID'] ) as $k => $v ) {
			$meta[ $k ] = $v[0];
		}
		$slug = '';
		$obj  = (int) ( $meta['_menu_item_object_id'] ?? 0 );
		if ( $obj ) {
			$op   = get_post( $obj );
			$slug = $op ? $op->post_name : '';
		}
		$items[] = [
			'src_id'     => (int) $it['ID'],
			'src_parent' => (int) ( $meta['_menu_item_menu_item_parent'] ?? 0 ),
			'pos'        => $pos++,
			'title'      => (string) $it['post_title'],
			'url'        => (string) ( $meta['_menu_item_url'] ?? '' ),
			'type'       => (string) ( $meta['_menu_item_type'] ?? 'custom' ),
			'object'     => (string) ( $meta['_menu_item_object'] ?? 'custom' ),
			'slug'       => $slug,
			'target'     => (string) ( $meta['_menu_item_target'] ?? '' ),
			'classes'    => (array) ( $meta['_menu_item_classes'] ?? [] ),
			'desc'       => (string) ( $meta['_menu_item_description'] ?? '' ),
			'status'     => (string) ( $it['post_status'] ?? 'publish' ),
		];
	}
	$menus[] = [ 'name' => $mt->name, 'items' => $items ];
}
file_put_contents( $out, json_encode(
	[
		'theme'        => [ 'stylesheet' => $stylesheet, 'template' => get_option( 'template' ) ],
		'options'      => $options,
		'menus'        => $menus,
		'menu_id2name' => $id2name,
	],
	JSON_UNESCAPED_UNICODE ) );
echo 'look exported -> ' . $out . ' (' . count( $menus ) . ' menus, ' . count( $options ) . " options)\n";

<?php
/**
 * look-import.php — applies a look-export bundle (ris.mk -> nerezi one-way).
 * Usage: wp eval-file look-import.php <look.json>
 * Rebuilds nav menus (items only; menu term ids stay stable), imports
 * widgets + customizer mods with menu term-id remapping, activates the
 * same theme. NEVER touches content, users, URLs or SSO options.
 */
$file = $args[0] ?? '';
if ( ! $file || ! file_exists( $file ) ) {
	WP_CLI::error( 'usage: look-import.php <look.json>' );
}
$b = json_decode( file_get_contents( $file ), true );
if ( ! $b ) {
	WP_CLI::error( 'bundle decode failed' );
}
$id2name  = $b['menu_id2name'] ?? [];  // src term id => name
$name2loc = [];                        // name => local term id

/* 1. menus: rebuild items in place */
foreach ( $b['menus'] as $menu ) {
	$term = term_exists( $menu['name'], 'nav_menu' );
	$mid  = $term ? (int) $term['term_id'] : (int) wp_create_nav_menu( $menu['name'] );
	if ( ! $mid ) {
		WP_CLI::warning( "menu create failed: {$menu['name']}" );
		continue;
	}
	$name2loc[ $menu['name'] ] = $mid;
	foreach ( (array) wp_get_nav_menu_items( $mid ) as $old ) {
		$old = (array) $old;
		wp_delete_post( (int) $old['ID'], true );
	}
	$src2new = [];
	foreach ( $menu['items'] as $it ) {           // pass 1: flat
		$object_id = 0;
		$type      = $it['type'];
		$object    = $it['object'];
		if ( 'post_type' === $type && $it['slug'] ) {
			$local = get_page_by_path( $it['slug'], OBJECT, [ 'post', 'page' ] );
			if ( ! $local ) {
				$type = 'custom';
				$object = 'custom';
			} else {
				$object_id = (int) $local->ID;
			}
		} elseif ( 'taxonomy' === $type ) {
			$type = 'custom';
			$object = 'custom';
		}
		$nid = wp_update_nav_menu_item(
			$mid,
			0,
			[
				'menu-item-title'     => $it['title'],
				'menu-item-url'       => $it['url'],
				'menu-item-type'      => $type,
				'menu-item-object'    => $object,
				'menu-item-object-id' => $object_id,
				'menu-item-status'    => $it['status'] ?: 'publish',
				'menu-item-target'    => $it['target'],
				'menu-item-classes'   => implode( ' ', array_filter( (array) $it['classes'] ) ),
				'menu-item-description' => $it['desc'],
			]
		);
		$src2new[ $it['src_id'] ] = (int) $nid;
	}
	foreach ( $menu['items'] as $it ) {           // pass 2: parenting + order
		$nid = $src2new[ $it['src_id'] ] ?? 0;
		if ( ! $nid ) {
			continue;
		}
		$pid = ( $it['src_parent'] && isset( $src2new[ $it['src_parent'] ] ) ) ? $src2new[ $it['src_parent'] ] : 0;
		wp_update_nav_menu_item( $mid, $nid, [ 'menu-item-parent' => $pid ] );
		wp_update_post( [ 'ID' => $nid, 'menu_order' => (int) $it['pos'] ] );
	}
	WP_CLI::log( "menu rebuilt: {$menu['name']} (" . count( $menu['items'] ) . ' items)' );
}

/* 2. options: theme_mods (+ location term-id remap), widgets, theme switch */
$mods_key = 'theme_mods_' . $b['theme']['stylesheet'];
foreach ( $b['options'] as $k => $v ) {
	if ( in_array( $k, [ 'stylesheet', 'template' ], true ) ) {
		continue;
	}
	if ( '_menu_item_parent' === $k ) {
		continue;
	}
	if ( 'custom_logo' === $k ) {
		continue; // keep local (both empty anyway)
	}
	if ( $k === $mods_key && is_array( $v ) ) {
		if ( ! empty( $v['nav_menu_locations'] ) && is_array( $v['nav_menu_locations'] ) ) {
			foreach ( $v['nav_menu_locations'] as $loc => $src_term ) {
				$name = $id2name[ (int) $src_term ] ?? '';
				if ( $name && isset( $name2loc[ $name ] ) ) {
					$v['nav_menu_locations'][ $loc ] = $name2loc[ $name ];
				}
			}
		}
		update_option( $mods_key, $v );
		continue;
	}
	if ( 'widget_nav_menu' === $k && is_array( $v ) ) {
		foreach ( $v as $i => $inst ) {
			if ( is_array( $inst ) && ! empty( $inst['nav_menu'] ) ) {
				$name = $id2name[ (int) $inst['nav_menu'] ] ?? '';
				$v[ $i ]['nav_menu'] = ( $name && isset( $name2loc[ $name ] ) ) ? $name2loc[ $name ] : 0;
			}
		}
		update_option( $k, $v );
		continue;
	}
	if ( 'sidebars_widgets' === $k || 0 === strpos( $k, 'widget_' ) || $k === $mods_key ) {
		update_option( $k, $v );
	}
}
update_option( 'stylesheet', $b['theme']['stylesheet'] );
update_option( 'template', $b['theme']['template'] );
WP_CLI::log( 'look-import done; activate-check: ' . get_option( 'stylesheet' ) );

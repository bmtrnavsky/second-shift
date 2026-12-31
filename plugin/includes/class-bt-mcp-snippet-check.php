<?php
/**
 * Snippet policy: which scanned findings may run in YOLO, which wait, and
 * whether a PHP snippet is clean enough for Smart mode to switch it on
 * without asking. Also checks code an ability from another plugin would save
 * or switch on.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BT_MCP_Snippet_Check {

	/**
	 * YOLO answer for one scan label: allow, wait, email, files or depends.
	 * Empty string for an unknown label (which fails closed).
	 *
	 * @param string $label Scan label, suffixes stripped.
	 * @return string
	 */
	public static function yolo_answer( $label ) {
		$map = array(
			// Always wait.
			'shell command'                    => 'wait',
			'code execution'                   => 'wait',
			'obfuscation'                      => 'wait',
			'user or role write'               => 'wait',
			'plugin or theme'                  => 'wait',
			'variable variable'                => 'wait',
			'variable function call'           => 'wait',
			'dynamic method call'              => 'wait',
			'dynamic class'                    => 'wait',
			'dynamic call'                     => 'wait',
			'dynamic hook name'                => 'wait',
			'option, login or capability hook' => 'wait',
			'dynamic define'                   => 'wait',
			'computed callback'                => 'wait',
			'second shift settings'            => 'wait',
			'eval'                             => 'wait',
			'create_function'                  => 'wait',
			'wp_insert_user'                   => 'wait',
			'wp_update_user'                   => 'wait',
			'add_role'                         => 'wait',
			'set_role'                         => 'wait',
			'add_cap'                          => 'wait',
			'backtick shell'                   => 'wait',
			'reflection call'                  => 'wait',
			'shortcode php'                    => 'wait',
			'admin or REST endpoint'           => 'wait',
			// Needs the snippet email switch.
			'sending email'                    => 'email',
			'wp_mail'                          => 'email',
			// Needs the snippet file switch.
			'file write'                       => 'files',
			'wp_filesystem write'              => 'files',
			'unlink'                           => 'files',
			// Allowed in YOLO.
			'file read'                        => 'allow',
			'network'                          => 'allow',
			'network request'                  => 'allow',
			'script execution'                 => 'allow',
			'cookie or storage'                => 'allow',
			'script-capable css'               => 'allow',
			'css import'                       => 'allow',
			'off-site resource'                => 'allow',
			'script or embed tag'              => 'allow',
			'inline event handler'             => 'allow',
			'framework event binding'          => 'allow',
			'script url'                       => 'allow',
			// Depends on the finding detail.
			'option write'                     => 'depends',
			'wpdb destructive query'           => 'depends',
			'dangerous class'                  => 'depends',
			'wp_delete_*'                      => 'depends',
			'include/require'                  => 'depends',
			'remote call to a non-site host'   => 'depends',
		);
		return isset( $map[ $label ] ) ? $map[ $label ] : '';
	}

	/**
	 * Label without the callback/string suffixes appended by the token scan.
	 *
	 * @param string $label Scan label.
	 * @return string
	 */
	public static function base_label( $label ) {
		$label = (string) $label;
		foreach ( array( ' (as a callback)', ' (named as a string)' ) as $suffix ) {
			if ( substr( $label, -strlen( $suffix ) ) === $suffix ) {
				return substr( $label, 0, -strlen( $suffix ) );
			}
		}
		return $label;
	}

	/**
	 * Whether a snippet may run in YOLO under the current snippet switches.
	 *
	 * @param string     $code     Code.
	 * @param string     $type     php, html, js or css.
	 * @param array|null $switches snippet_email, snippet_files; read live when null.
	 * @return array{allowed:bool,reason:string}
	 */
	public static function yolo_decision( $code, $type = 'php', $switches = null ) {
		if ( null === $switches ) {
			$all      = class_exists( 'BT_MCP_Mail_File_Switches' ) ? BT_MCP_Mail_File_Switches::all() : array();
			$switches = array(
				'snippet_email' => ! empty( $all['snippet_email'] ),
				'snippet_files' => ! empty( $all['snippet_files'] ),
			);
		}
		$findings = BT_MCP_Risk::scan_snippet_findings( $code, $type );
		if ( null === $findings ) {
			return self::deny( 'The snippet scan could not read the code, so it waits.' );
		}
		$grouped = array();
		foreach ( $findings as $finding ) {
			$base                = self::base_label( $finding['label'] );
			$grouped[ $base ][] = (string) $finding['detail'];
		}
		$email = false;
		$files = false;
		foreach ( $grouped as $label => $details ) {
			$answer = self::yolo_answer( $label );
			if ( '' === $answer ) {
				return self::deny( 'The snippet check has no YOLO rule for ' . $label . ', so it waits.' );
			}
			if ( 'wait' === $answer ) {
				return self::deny( 'This snippet uses ' . $label . ', which waits in YOLO.' );
			}
			if ( 'email' === $answer ) {
				$email = true;
				continue;
			}
			if ( 'files' === $answer ) {
				$files = true;
				continue;
			}
			if ( 'allow' === $answer ) {
				continue;
			}
			$depends = self::depends_decision( $label, $details );
			if ( 'wait' === $depends ) {
				return self::deny( self::depends_reason( $label, $details ) );
			}
			if ( 'email' === $depends ) {
				$email = true;
			} elseif ( 'files' === $depends ) {
				$files = true;
			}
		}
		if ( $email && empty( $switches['snippet_email'] ) ) {
			return self::deny( 'This snippet sends email, and the snippet email switch is off.' );
		}
		if ( $files && empty( $switches['snippet_files'] ) ) {
			return self::deny( 'This snippet writes files, and the snippet file switch is off.' );
		}
		return array( 'allowed' => true, 'reason' => '' );
	}

	/**
	 * Answer for a finding whose label depends on its detail.
	 *
	 * @param string   $label   Base label.
	 * @param string[] $details Details from all findings with this label.
	 * @return string allow, wait, email or files.
	 */
	private static function depends_decision( $label, $details ) {
		if ( 'option write' === $label ) {
			return self::option_answer( $details );
		}
		if ( 'wpdb destructive query' === $label ) {
			return self::db_answer( $details );
		}
		if ( 'dangerous class' === $label ) {
			return self::class_answer( $details );
		}
		if ( 'wp_delete_*' === $label ) {
			return self::delete_answer( $details );
		}
		if ( 'include/require' === $label ) {
			return self::include_answer( $details );
		}
		if ( 'remote call to a non-site host' === $label ) {
			foreach ( $details as $host ) {
				if ( '' !== $host && BT_MCP_Risk::is_mail_host( $host ) ) {
					return 'email';
				}
			}
			return 'allow';
		}
		return 'wait';
	}

	/**
	 * Plain reason for a detail-dependent wait.
	 *
	 * @param string   $label   Base label.
	 * @param string[] $details Details.
	 * @return string
	 */
	private static function depends_reason( $label, $details ) {
		if ( 'option write' === $label ) {
			foreach ( $details as $name ) {
				if ( '' === $name ) {
					return 'This snippet writes an option whose name cannot be read, so it waits in YOLO.';
				}
				if ( '*' !== $name && self::forbidden_option( $name ) ) {
					return 'This snippet changes the "' . $name . '" option, which controls access, so it waits in YOLO.';
				}
			}
		}
		if ( 'wpdb destructive query' === $label ) {
			return 'This snippet runs a database query whose table cannot be named or touches users, user meta or options, so it waits in YOLO.';
		}
		if ( 'dangerous class' === $label ) {
			return 'This snippet uses a class that waits in YOLO.';
		}
		if ( 'wp_delete_*' === $label ) {
			return 'This snippet deletes something other than content, so it waits in YOLO.';
		}
		if ( 'include/require' === $label ) {
			return 'This snippet includes a file outside WordPress core\'s include folders, or a path the scan cannot read, so it waits in YOLO.';
		}
		return 'This snippet has a finding that waits in YOLO.';
	}

	/**
	 * Option writes: ordinary names run, access options and unreadable names wait.
	 *
	 * @param string[] $details Option names, '*' or ''.
	 * @return string
	 */
	private static function option_answer( $details ) {
		foreach ( $details as $name ) {
			if ( '' === $name ) {
				return 'wait';
			}
			if ( '*' !== $name && self::forbidden_option( $name ) ) {
				return 'wait';
			}
		}
		return 'allow';
	}

	/**
	 * Whether an option controls access or is Second Shift's own.
	 *
	 * @param string $name Option name.
	 * @return bool
	 */
	private static function forbidden_option( $name ) {
		$name = strtolower( trim( (string) $name ) );
		if ( in_array( $name, array( 'default_role', 'users_can_register', 'admin_email', 'active_plugins' ), true ) ) {
			return true;
		}
		if ( preg_match( '/(^|_)user_roles$/', $name ) ) {
			return true;
		}
		return (bool) preg_match( '/bt_?mcp|bt-mcp|yolo_ack/i', $name );
	}

	/**
	 * Table queries: a named table runs unless it holds users, user meta or options.
	 *
	 * @param string[] $details Comma-joined table lists or ''.
	 * @return string
	 */
	private static function db_answer( $details ) {
		foreach ( $details as $detail ) {
			if ( '' === $detail ) {
				return 'wait';
			}
			foreach ( explode( ',', $detail ) as $table ) {
				if ( self::forbidden_table( $table ) ) {
					return 'wait';
				}
			}
		}
		return 'allow';
	}

	/**
	 * Whether a table is the users, user meta or options table.
	 *
	 * @param string $table Table name.
	 * @return bool
	 */
	public static function forbidden_table( $table ) {
		$table = strtolower( trim( (string) $table ) );
		return (bool) preg_match( '/(^|_)(users|usermeta|user_meta|options)$/', $table );
	}

	/**
	 * File classes need the snippet file switch; every other dangerous class waits.
	 *
	 * @param string[] $details Class names.
	 * @return string
	 */
	private static function class_answer( $details ) {
		$names = array();
		foreach ( $details as $detail ) {
			foreach ( explode( ',', $detail ) as $name ) {
				$name = strtolower( trim( $name ) );
				if ( '' !== $name ) {
					$names[] = $name;
				}
			}
		}
		if ( empty( $names ) ) {
			return 'wait';
		}
		$file_classes = array( 'splfileobject', 'spltempfileobject', 'wp_filesystem', 'wp_filesystem_base', 'wp_filesystem_direct', 'wp_filesystem_ssh2', 'wp_filesystem_ftpext', 'wp_filesystem_ftpsockets' );
		$need_files   = false;
		foreach ( $names as $name ) {
			if ( in_array( $name, $file_classes, true ) ) {
				$need_files = true;
				continue;
			}
			return 'wait';
		}
		return $need_files ? 'files' : 'allow';
	}

	/**
	 * Deletes: deleting content runs, deleting anything else waits.
	 *
	 * @param string[] $details Function names.
	 * @return string
	 */
	private static function delete_answer( $details ) {
		$names = array();
		foreach ( $details as $detail ) {
			foreach ( explode( ',', $detail ) as $name ) {
				$name = strtolower( trim( $name ) );
				if ( '' !== $name ) {
					$names[] = $name;
				}
			}
		}
		if ( empty( $names ) ) {
			return 'wait';
		}
		$allowed = array( 'wp_delete_post', 'wp_delete_attachment', 'wp_delete_term', 'wp_delete_comment' );
		foreach ( $names as $name ) {
			if ( ! in_array( $name, $allowed, true ) ) {
				return 'wait';
			}
		}
		return 'allow';
	}

	/**
	 * Includes: a fixed path under wp-admin/includes/ or wp-includes/ runs.
	 *
	 * @param string[] $details Paths.
	 * @return string
	 */
	private static function include_answer( $details ) {
		$root = defined( 'ABSPATH' ) ? rtrim( str_replace( '\\', '/', ABSPATH ), '/' ) . '/' : '';
		$core = defined( 'WPINC' ) ? trim( str_replace( '\\', '/', WPINC ), '/' ) . '/' : 'wp-includes/';
		if ( '' === $root ) {
			return 'wait';
		}
		$ok_bases = array( $root . 'wp-admin/includes/', $root . $core );
		foreach ( $details as $path ) {
			if ( '' === $path || false !== strpos( $path, '..' ) ) {
				return 'wait';
			}
			$path = str_replace( '\\', '/', $path );
			// Relative paths resolve against the working directory, not ABSPATH.
			if ( '/' !== substr( $path, 0, 1 ) && ! preg_match( '#^[A-Za-z]:/#', $path ) ) {
				return 'wait';
			}
			$ok = false;
			foreach ( $ok_bases as $base ) {
				if ( 0 === strpos( $path, $base ) ) {
					$ok = true;
					break;
				}
			}
			if ( ! $ok ) {
				return 'wait';
			}
			$real = realpath( $path );
			if ( false !== $real ) {
				// A symlink inside core can point anywhere; check where it lands.
				$real    = str_replace( '\\', '/', $real );
				$real_ok = false;
				foreach ( $ok_bases as $base ) {
					$base_real = realpath( $base );
					if ( false === $base_real ) {
						continue;
					}
					$base_real = rtrim( str_replace( '\\', '/', $base_real ), '/' ) . '/';
					if ( 0 === strpos( $real, $base_real ) ) {
						$real_ok = true;
						break;
					}
				}
				if ( ! $real_ok ) {
					return 'wait';
				}
			} elseif ( is_link( $path ) ) {
				return 'wait';
			}
		}
		return 'allow';
	}

	/**
	 * Whether WordPress's safe-HTML filter keeps an HTML snippet's meaning.
	 * Attribute order, quoting style and a self-closing slash do not matter;
	 * anything the filter would strip or rewrite waits for the owner in Smart.
	 *
	 * @param string $code HTML code.
	 * @return bool
	 */
	public static function html_is_safe( $code ) {
		if ( ! function_exists( 'wp_kses_post' ) ) {
			return false;
		}
		$code = (string) $code;
		$mine = self::html_canonical( $code );
		return null !== $mine && $mine === self::html_canonical( (string) wp_kses_post( $code ) );
	}

	/**
	 * Canonical HTML: text as-is, tags with their attributes sorted and quoted
	 * the same way so attribute order and a self-closing slash compare equal.
	 * Null when a tag's attributes are malformed or repeat a name, so a
	 * difference WordPress's filter would make still waits.
	 *
	 * @param string $html HTML.
	 * @return string|null
	 */
	private static function html_canonical( $html ) {
		$bad = false;
		// A tag stops at the first > outside quotes; attribute values that
		// contain > stay part of the same tag.
		$out = preg_replace_callback(
			'#<(/?)([a-zA-Z][a-zA-Z0-9:-]*)((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>#s',
			static function ( $m ) use ( &$bad ) {
				$name = strtolower( $m[2] );
				if ( '/' === $m[1] ) {
					return '</' . $name . '>';
				}
				$rest = preg_replace( '#\s*/\s*$#', '', $m[3] );
				$pair = '([a-zA-Z_:][a-zA-Z0-9_.:-]*)(?:\s*=\s*("[^"]*"|\'[^\']*\'|[^\s"\'>]+))?';
				if ( '' !== $rest && ! preg_match( '#^(?:\s*' . $pair . ')+$#', $rest ) ) {
					$bad = true;
					return '';
				}
				$attrs = array();
				if ( '' !== $rest && preg_match_all( '#' . $pair . '#', $rest, $pairs, PREG_SET_ORDER ) ) {
					foreach ( $pairs as $p ) {
						$key = strtolower( $p[1] );
						if ( isset( $attrs[ $key ] ) ) {
							// WordPress keeps the first duplicate; treating a repeat as unsafe avoids guessing.
							$bad = true;
							return '';
						}
						$attrs[ $key ] = isset( $p[2] ) && '' !== $p[2] ? $key . '="' . trim( $p[2], "\"'" ) . '"' : $key;
					}
				}
				ksort( $attrs, SORT_STRING );
				return '<' . $name . ( $attrs ? ' ' . implode( ' ', $attrs ) : '' ) . '>';
			},
			$html
		);
		return ( $bad || null === $out ) ? null : $out;
	}

	/**
	 * @param string $reason Reason.
	 * @return array{allowed:bool,reason:string}
	 */
	private static function deny( $reason ) {
		return array( 'allowed' => false, 'reason' => (string) $reason );
	}

	/**
	 * Stop reason for a bridged ability whose category is code, or null
	 * when its code may run. Scans code in the input, or the saved snippet
	 * when the call switches one on.
	 *
	 * @param object $ability Ability.
	 * @param array  $args    Call arguments.
	 * @return string|null
	 */
	public static function ability_stop( $ability, $args ) {
		$input = self::ability_input( $ability, $args );
		$items = array_values( array_filter( self::input_code_items( $input ), static function ( $item ) {
			return '' !== trim( (string) $item['code'] );
		} ) );
		if ( self::ability_turning_on( $input ) && self::saved_snippet_id( $input ) > 0 ) {
			$saved = self::read_saved_snippet( $ability, $input );
			if ( null === $saved ) {
				return 'Turning on a saved snippet waits: the saved code could not be read.';
			}
			$items[] = $saved;
		}
		foreach ( $items as $item ) {
			$decision = self::yolo_decision( $item['code'], $item['type'] );
			if ( ! $decision['allowed'] ) {
				return $decision['reason'];
			}
		}
		return null;
	}

	/**
	 * Input core would run the ability with.
	 *
	 * @param object $ability Ability.
	 * @param array  $args    Call arguments.
	 * @return array
	 */
	private static function ability_input( $ability, $args ) {
		$input = null;
		if ( function_exists( 'bt_mcp_ability_normalized_input' ) ) {
			$input = bt_mcp_ability_normalized_input( $ability, $args );
		}
		if ( ! is_array( $input ) && function_exists( 'bt_mcp_ability_static_input' ) ) {
			$input = bt_mcp_ability_static_input( $ability, $args );
		}
		return is_array( $input ) ? $input : array();
	}

	/**
	 * Whether the call switches a snippet on.
	 *
	 * @param array $input Input.
	 * @return bool
	 */
	private static function ability_turning_on( $input ) {
		$active = isset( $input['active'] ) ? $input['active'] : null;
		return ( true === $active || 1 === $active || '1' === $active || 'true' === strtolower( (string) $active ) );
	}

	/**
	 * Snippet id in the input, or 0.
	 *
	 * @param array $input Input.
	 * @return int
	 */
	private static function saved_snippet_id( $input ) {
		foreach ( array( 'id', 'snippet_id' ) as $key ) {
			if ( isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) ) {
				return absint( $input[ $key ] );
			}
		}
		return 0;
	}

	/**
	 * Code strings in the input with their type.
	 *
	 * @param array $input Ability input.
	 * @return array<int,array{code:string,type:string}>
	 */
	private static function input_code_items( $input ) {
		$default = self::type_from_string( isset( $input['code_type'] ) ? $input['code_type'] : '' );
		$items   = array();
		$walk    = function ( $value, $key ) use ( &$walk, &$items, $default ) {
			if ( is_array( $value ) ) {
				foreach ( $value as $k => $v ) {
					$walk( $v, is_string( $k ) ? $k : (string) $key );
				}
				return;
			}
			if ( ! is_string( $value ) || ! is_string( $key ) ) {
				return;
			}
			if ( preg_match( '/code_type$/i', $key ) || ! preg_match( '/^(code|source|script|snippet|php|html|js|css)$/i', $key ) ) {
				return;
			}
			$type = in_array( strtolower( $key ), array( 'php', 'html', 'js', 'css' ), true ) ? strtolower( $key ) : $default;
			$items[] = array( 'code' => $value, 'type' => $type );
		};
		$walk( $input, '' );
		return $items;
	}

	/**
	 * Map a snippet type name to the scanner's types.
	 *
	 * @param mixed $type Type name.
	 * @return string
	 */
	private static function type_from_string( $type ) {
		$type = strtolower( trim( (string) $type ) );
		if ( in_array( $type, array( 'html', 'js', 'css' ), true ) ) {
			return $type;
		}
		if ( in_array( $type, array( 'javascript', 'scss', 'sass' ), true ) ) {
			return 'javascript' === $type ? 'js' : 'css';
		}
		return 'php';
	}

	/**
	 * Read the saved snippet an ability is about to switch on, through the
	 * same plugin's read-only get-snippet ability. Null when it cannot be read.
	 *
	 * @param object $ability Ability being run.
	 * @param array  $input   Input.
	 * @return array{code:string,type:string}|null
	 */
	private static function read_saved_snippet( $ability, $input ) {
		if ( ! function_exists( 'wp_has_ability' ) || ! function_exists( 'wp_get_ability' ) ) {
			return null;
		}
		$name = (string) $ability->get_name();
		$ns   = strtok( $name, '/' );
		if ( ! is_string( $ns ) || '' === $ns ) {
			return null;
		}
		$read_name = $ns . '/get-snippet';
		if ( ! wp_has_ability( $read_name ) ) {
			return null;
		}
		$id = self::saved_snippet_id( $input );
		if ( $id <= 0 ) {
			return null;
		}
		try {
			$reader = wp_get_ability( $read_name );
			if ( ! $reader ) {
				return null;
			}
			if ( function_exists( 'bt_mcp_abilities_classified' ) && 'read' !== bt_mcp_abilities_classified( $reader )['risk'] ) {
				return null;
			}
			$result = $reader->execute( array( 'id' => $id ) );
		} catch ( Throwable $e ) {
			return null;
		}
		if ( is_wp_error( $result ) || ! is_array( $result ) || ! isset( $result['code'] ) || ! is_string( $result['code'] ) ) {
			return null;
		}
		return array(
			'code' => $result['code'],
			'type' => self::type_from_string( isset( $result['code_type'] ) ? $result['code_type'] : '' ),
		);
	}
}

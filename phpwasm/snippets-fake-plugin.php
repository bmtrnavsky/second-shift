<?php
/**
 * A fake Code Snippets 4.0 surface for the snippet-tool tests: the functions
 * and classes BT_MCP_Snippets_Adapter calls, modelled on the real plugin's
 * behaviour (cache, locked-in-options, trashed as active -1, save_snippet()
 * test-running an ACTIVE php snippet, activate_snippet() returning a string on
 * failure, recently_active_snippets on deactivate).
 *
 * Every path that would execute snippet code increments
 * $GLOBALS['cs_exec_total']. The tests assert it stays 0 (falsifier F1).
 *
 * Braced namespaces: this file is required at runtime, after the
 * plugin-absent tests, so those see no Code_Snippets functions at all.
 */

namespace Code_Snippets\Model {

	class Snippet {
		public $id = 0;
		public $name = '';
		public $desc = '';
		public $code = '';
		public $tags = array();
		public $scope = 'global';
		public $priority = 10;
		public $active = false;
		public $trashed = false;
		public $locked = false;
		public $modified = '';
		public $network = false;

		public function __construct( $data = null ) {
			if ( ! is_array( $data ) ) {
				return;
			}
			foreach ( $data as $k => $v ) {
				if ( 'description' === $k ) {
					$k = 'desc';
				}
				if ( 'tags' === $k ) {
					$v = \Code_Snippets\code_snippets_build_tags_array( $v );
				}
				if ( 'active' === $k ) {
					if ( -1 === (int) $v ) {
						$this->trashed = true;
						$v             = false;
					} else {
						$v = 1 === (int) $v && 'condition' !== ( $data['scope'] ?? 'global' );
					}
				}
				if ( in_array( $k, array( 'id', 'priority' ), true ) ) {
					$v = (int) $v;
				}
				if ( property_exists( $this, $k ) ) {
					$this->$k = $v;
				}
			}
		}

		public static function get_type_from_scope( string $scope ): string {
			if ( '-css' === substr( $scope, -4 ) ) {
				return 'css';
			} elseif ( '-js' === substr( $scope, -3 ) ) {
				return 'js';
			} elseif ( 'content' === substr( $scope, -7 ) ) {
				return 'html';
			} elseif ( 'condition' === $scope ) {
				return 'cond';
			}
			return 'php';
		}

		public static function get_all_scopes(): array {
			return array( 'global', 'admin', 'front-end', 'single-use', 'content', 'head-content', 'body-content', 'footer-content', 'admin-css', 'site-css', 'site-head-js', 'site-footer-js', 'condition' );
		}

		public function get_type() {
			return self::get_type_from_scope( $this->scope );
		}
	}
}

namespace Code_Snippets\Utils {

	function get_self_option( bool $network, string $option, $default_value = false ) {
		return $network ? \get_site_option( $option, $default_value ) : \get_option( $option, $default_value );
	}

	/** Same contract as the real Validator: redeclared names only, never runs code. */
	class Validator {
		private $code;
		public function __construct( string $code ) {
			$this->code = $code;
		}
		public function validate() {
			$tokens = token_get_all( "<?php\n" . $this->code );
			$count  = count( $tokens );
			for ( $i = 0; $i < $count; $i++ ) {
				if ( is_array( $tokens[ $i ] ) && T_FUNCTION === $tokens[ $i ][0] ) {
					for ( $j = $i + 1; $j < $count; $j++ ) {
						if ( is_array( $tokens[ $j ] ) && T_STRING === $tokens[ $j ][0] ) {
							if ( function_exists( $tokens[ $j ][1] ) ) {
								return array( 'message' => 'Cannot redeclare function ' . $tokens[ $j ][1] . '.', 'line' => $tokens[ $j ][2] );
							}
							break;
						}
						if ( '(' === $tokens[ $j ] ) {
							break;
						}
					}
				}
			}
			return false;
		}
	}
}

namespace Code_Snippets {

	use Code_Snippets\Model\Snippet;
	use Code_Snippets\Utils\Validator;

	define( 'CODE_SNIPPETS_VERSION', '4.0.0' );

	class Fake_DB {
		public $table = 'wp_snippets';
		public $ms_table = 'wp_ms_snippets';
		public function get_table_name( ?bool $network = null ): string {
			return $network ? $this->ms_table : $this->table;
		}
	}

	class Fake_Plugin {
		public $db;
		public function __construct() {
			$this->db = new Fake_DB();
		}
		public function get_cap(): string {
			return (string) $GLOBALS['cs_cap'];
		}
	}

	function code_snippets(): Fake_Plugin {
		static $plugin = null;
		if ( null === $plugin ) {
			$plugin = new Fake_Plugin();
		}
		return $plugin;
	}

	function code_snippets_build_tags_array( $tags ): array {
		if ( empty( $tags ) ) {
			return array();
		}
		if ( is_string( $tags ) ) {
			$tags = explode( ',', str_replace( ', ', ',', \wp_strip_all_tags( $tags ) ) );
		}
		return (array) $tags;
	}

	function row_to_snippet( $row ) {
		$s         = new Snippet( $row );
		$s->locked = ! empty( $GLOBALS['cs_locked'][ (int) $row['id'] ] );
		return $s;
	}

	function get_snippets( array $ids = array(), ?bool $network = null ): array {
		if ( ! is_array( $GLOBALS['cs_cache'] ) ) {
			$GLOBALS['cs_cache'] = array();
			foreach ( $GLOBALS['cs_table'] as $row ) {
				$GLOBALS['cs_cache'][] = row_to_snippet( $row );
			}
		}
		return $GLOBALS['cs_cache'];
	}

	function get_snippet( int $id = 0, ?bool $network = null ): ?Snippet {
		if ( is_array( $GLOBALS['cs_cache'] ) ) {
			foreach ( $GLOBALS['cs_cache'] as $s ) {
				if ( $s->id === $id ) {
					return $s;
				}
			}
		}
		if ( $id > 0 && isset( $GLOBALS['cs_table'][ $id ] ) ) {
			return row_to_snippet( $GLOBALS['cs_table'][ $id ] );
		}
		return new Snippet();
	}

	function clean_snippets_cache( string $table_name ) {
		$GLOBALS['cs_cache'] = null;
	}

	function normalize_snippet_code( string $code, string $type ): string {
		if ( 'php' === $type ) {
			$code = preg_replace( '/\A\s*<\?(?:php\b)?/i', '', $code );
			$code = preg_replace( '/\?>\s*\z/', '', $code );
		}
		return preg_replace( '/\A\R/', '', $code );
	}

	function execute_snippet( string $code, int $id = 0, bool $force = false ) {
		$GLOBALS['cs_exec_total'] = ( $GLOBALS['cs_exec_total'] ?? 0 ) + 1;
		return null;
	}

	function test_snippet_code( Snippet $snippet ) {
		execute_snippet( $snippet->code, $snippet->id );
	}

	function save_snippet( $snippet ): ?Snippet {
		if ( ! empty( $GLOBALS['cs_create_fail'] ) ) {
			return null;
		}
		$snippet->code = normalize_snippet_code( $snippet->code, $snippet->get_type() );
		if ( 'php' === $snippet->get_type() && $snippet->active && 'single-use' !== $snippet->scope ) {
			test_snippet_code( $snippet );
		}
		$id = $snippet->id;
		if ( 0 === $id ) {
			$id = $GLOBALS['cs_next_id']++;
		}
		$GLOBALS['cs_table'][ $id ] = array(
			'id'          => $id,
			'name'        => $snippet->name,
			'description' => $snippet->desc,
			'code'        => $snippet->code . ( ! empty( $GLOBALS['cs_mangle_create'] ) ? ' ' : '' ),
			'tags'        => implode( ', ', $snippet->tags ),
			'scope'       => $snippet->scope,
			'priority'    => (string) $snippet->priority,
			'active'      => $snippet->active ? '1' : '0',
			'modified'    => gmdate( 'Y-m-d H:i:s' ),
		);
		clean_snippets_cache( 'wp_snippets' );
		return get_snippet( $id );
	}

	function activate_snippet( int $id, ?bool $network = null ) {
		$snippet = get_snippet( $id );
		if ( 0 === $snippet->id ) {
			return 'Could not locate snippet with ID ' . $id . '.';
		}
		if ( 'php' === $snippet->get_type() ) {
			$validator = new Validator( $snippet->code );
			if ( $validator->validate() ) {
				return 'Could not activate snippet: code did not pass validation.';
			}
		}
		if ( empty( $GLOBALS['cs_activate_noop'] ) ) {
			$GLOBALS['cs_table'][ $id ]['active'] = '1';
		}
		clean_snippets_cache( 'wp_snippets' );
		return get_snippet( $id );
	}

	function deactivate_snippet( int $id, ?bool $network = null ): ?Snippet {
		if ( ! empty( $GLOBALS['cs_deactivate_fail'] ) || ! isset( $GLOBALS['cs_table'][ $id ] ) ) {
			return null;
		}
		$GLOBALS['cs_table'][ $id ]['active'] = '0';
		$recent        = \get_option( 'recently_active_snippets', array() );
		$recent[ $id ] = time();
		\update_option( 'recently_active_snippets', $recent );
		clean_snippets_cache( 'wp_snippets' );
		return get_snippet( $id );
	}

	function delete_snippet( int $id, ?bool $network = null ): bool {
		unset( $GLOBALS['cs_table'][ $id ] );
		clean_snippets_cache( 'wp_snippets' );
		return true;
	}
}

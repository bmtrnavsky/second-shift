<?php
/**
 * Abilities bridge: wp_list_abilities, wp_get_ability, wp_run_ability.
 *
 * Any plugin that registers WordPress Abilities (core 6.9+) becomes callable
 * through Second Shift with no per-plugin code. Each ability's own
 * permission_callback stays the final authority: the bridge never grants
 * anything the ability would refuse.
 *
 * Rules this file holds (Abilities Bridge Build Spec section 7):
 * - Every run goes through $ability->execute(). The execute callback is never
 *   read or called directly, and WP_Ability is never reflected.
 * - No elevation: this file never switches the current user and never hooks
 *   the permission, pre-execute or capability filters.
 * - The bridge pre-check (check_permissions on the normalized input) must
 *   return exactly true before execute(); core then checks again.
 * - bt-mcp/* (self-calls) and mcp-adapter/* (a second, ungated path to every
 *   ability) are never listed or run. Explicit meta.mcp.public false and a
 *   malformed meta.mcp are excluded. Excluded and unknown names give the same
 *   not-found error.
 * - Risk comes from the ability's annotations on every call: the live
 *   registration is re-read, never a stale copy. Repeat lookups of the
 *   same registered object reuse a request-local copy (keyed by ability
 *   name and validated by object identity), so listing 50 abilities does
 *   not classify the same registration 50 times; re-registering an
 *   ability swaps the object and the next call re-reads its annotations.
 *   Annotations missing, null or malformed mean 'unknown', which is gated as
 *   destructive in every mode, permanently.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Kill switch option (default on). */
const BT_MCP_ABILITIES_OPTION = 'bt_mcp_abilities_bridge';
/** Largest accepted `input`, JSON-encoded (64 KB). */
const BT_MCP_ABILITIES_INPUT_MAX = 65536;
/** Largest returned `result`, JSON-encoded (256 KB). */
const BT_MCP_ABILITIES_RESULT_MAX = 262144;
/** Longest description in list rows. */
const BT_MCP_ABILITIES_DESC_MAX = 300;

/**
 * Whether the owner left the bridge on (option bt_mcp_abilities_bridge;
 * missing means on).
 *
 * @return bool
 */
function bt_mcp_abilities_enabled() {
	$raw = get_option( BT_MCP_ABILITIES_OPTION, '1' );
	if ( is_bool( $raw ) ) {
		return $raw;
	}
	return ! in_array( strtolower( trim( (string) $raw ) ), array( '0', 'off', 'no', 'false' ), true );
}

/**
 * Whether core's Abilities API is loaded (WordPress 6.9+).
 *
 * @return bool
 */
function bt_mcp_abilities_available() {
	return function_exists( 'wp_get_abilities' ) && function_exists( 'wp_get_ability' ) && function_exists( 'wp_has_ability' ) && class_exists( 'WP_Ability' );
}

/**
 * Kill switch, then API presence.
 *
 * @return true|WP_Error
 */
function bt_mcp_abilities_guard() {
	if ( ! bt_mcp_abilities_enabled() ) {
		return new WP_Error( 'bt_mcp_bridge_disabled', 'The Abilities bridge is switched off in Settings > Second Shift MCP. Nothing was run.', array( 'status' => 403, 'executed' => false ) );
	}
	if ( ! bt_mcp_abilities_available() ) {
		return new WP_Error( 'bt_mcp_abilities_unavailable', 'This site has no WordPress Abilities API (needs WordPress 6.9 or later). Nothing was run.', array( 'status' => 501, 'executed' => false ) );
	}
	return true;
}

/**
 * Why an ability is hidden from the bridge ('' when it is not).
 *
 * @param WP_Ability $ability Ability.
 * @return string self, adapter, mcp_private or mcp_malformed.
 */
function bt_mcp_abilities_exclusion( $ability ) {
	$name = (string) $ability->get_name();
	if ( 0 === strpos( $name, 'bt-mcp/' ) ) {
		return 'self';
	}
	if ( 0 === strpos( $name, 'mcp-adapter/' ) ) {
		return 'adapter';
	}
	$meta = $ability->get_meta();
	if ( ! is_array( $meta ) || ! array_key_exists( 'mcp', $meta ) ) {
		return '';
	}
	if ( ! is_array( $meta['mcp'] ) ) {
		return 'mcp_malformed';
	}
	if ( array_key_exists( 'public', $meta['mcp'] ) && ! BT_MCP_Risk::truthy( $meta['mcp']['public'] ) ) {
		return 'mcp_private';
	}
	return '';
}

/**
 * Risk class from the ability's self-declared annotations (spec section 3).
 * Only strict booleans count; anything else falls to 'unknown'. A
 * contradictory readonly + destructive pair reads as destructive.
 *
 * @param array|mixed $meta Ability meta.
 * @return array risk (read, additive, destructive, unknown) and annotations.
 */
function bt_mcp_abilities_classify( $meta ) {
	$ann = is_array( $meta ) && isset( $meta['annotations'] ) && is_array( $meta['annotations'] ) ? $meta['annotations'] : null;
	$out = array(
		'readonly'    => null,
		'destructive' => null,
		'idempotent'  => null,
	);
	if ( null === $ann ) {
		return array( 'risk' => 'unknown', 'annotations' => $out );
	}
	foreach ( array_keys( $out ) as $key ) {
		$out[ $key ] = array_key_exists( $key, $ann ) && is_bool( $ann[ $key ] ) ? $ann[ $key ] : null;
	}
	if ( true === $out['destructive'] ) {
		$risk = 'destructive';
	} elseif ( true === $out['readonly'] ) {
		$risk = 'read';
	} elseif ( false === $out['destructive'] ) {
		$risk = 'additive';
	} else {
		$risk = 'unknown';
	}
	return array( 'risk' => $risk, 'annotations' => $out );
}

/**
 * Classification of one ability, with a request-local copy.
 *
 * Pure annotation reads are cheap, but verdict, permission pre-check,
 * search and list can classify the same registration several times per
 * request. The copy is keyed by ability name AND validated against the
 * live registered object: a re-registered ability is a new object, so
 * the next call re-reads its annotations rather than reusing the old
 * risk. The ability's own permission check still runs live on every
 * call; only the annotation read is memoized.
 *
 * @param WP_Ability $ability Ability.
 * @return array risk and annotations, as bt_mcp_abilities_classify().
 */
function bt_mcp_abilities_classified( $ability ) {
	static $cache = array();
	$name = (string) $ability->get_name();
	if ( isset( $cache[ $name ] ) && $cache[ $name ][0] === $ability ) {
		return $cache[ $name ][1];
	}
	$class = bt_mcp_abilities_classify( $ability->get_meta() );
	$cache[ $name ] = array( $ability, $class );
	return $class;
}

/**
 * Whether a risk class is gated as destructive (admin pin, approval).
 *
 * @param string $risk Risk.
 * @return bool
 */
function bt_mcp_abilities_risk_is_destructive( $risk ) {
	return 'read' !== $risk && 'additive' !== $risk;
}

/**
 * Whether an acting call needs approval. With an ability given, the owner's
 * Run / Ask / Block choice and the action category decide; without one, the
 * content/read defaults for a risk class apply.
 *
 * @param string      $mode    safe, smart or yolo.
 * @param string      $risk    Risk.
 * @param object|null $ability Ability when known.
 * @param array       $args    Call arguments.
 * @return bool
 */
function bt_mcp_abilities_needs_approval( $mode, $risk, $ability = null, $args = array() ) {
	if ( $ability instanceof WP_Ability ) {
		$decision = bt_mcp_ability_decision( $ability, $args );
		return 'park' === $decision['verdict'];
	}
	if ( 'read' === $risk || 'yolo' === $mode ) {
		return false;
	}
	if ( 'safe' === $mode ) {
		return true;
	}
	return bt_mcp_abilities_risk_is_destructive( $risk );
}

/**
 * Admin pin for destructive and unknown abilities, in every mode: the same
 * designated-admin rule (and error code) the static dangerous tools use.
 *
 * @param string $risk Risk.
 * @return true|WP_Error
 */
function bt_mcp_abilities_admin_pin( $risk ) {
	$admin_id = BT_MCP_Capabilities::admin_user_id();
	if ( 0 === $admin_id || (int) get_current_user_id() !== $admin_id ) {
		return new WP_Error( 'bt_mcp_admin_only', 'This ability is ' . ( 'unknown' === $risk ? 'unannotated (treated as destructive)' : 'destructive' ) . ', so it is restricted to the designated admin user. Nothing was run.', array( 'status' => 403, 'executed' => false, 'risk' => $risk ) );
	}
	return true;
}

/**
 * Not-found error. Unknown and excluded names share it, so the error does
 * not reveal whether an excluded ability exists.
 *
 * @return WP_Error
 */
function bt_mcp_abilities_not_found() {
	return new WP_Error( 'bt_mcp_ability_not_found', 'No ability by that name is available through Second Shift. Use wp_list_abilities to see what is.', array( 'status' => 404, 'executed' => false ) );
}

/**
 * Bad-input error.
 *
 * @param string $message Message.
 * @param array  $extra   Extra data.
 * @return WP_Error
 */
function bt_mcp_abilities_bad_input( $message, $extra = array() ) {
	return new WP_Error( 'bt_mcp_ability_bad_input', $message, array_merge( array( 'status' => 400, 'executed' => false ), $extra ) );
}

/**
 * Look one ability up by name, exclusions applied.
 *
 * @param mixed $name Ability name.
 * @return WP_Ability|WP_Error
 */
function bt_mcp_abilities_lookup( $name ) {
	if ( ! is_string( $name ) || ! preg_match( '/^[a-z0-9-]+\/[a-z0-9-]+$/', $name ) ) {
		return bt_mcp_abilities_bad_input( 'ability must be a name such as "my-plugin/my-ability" (lowercase letters, digits, dashes, one slash).' );
	}
	if ( ! wp_has_ability( $name ) ) {
		return bt_mcp_abilities_not_found();
	}
	$ability = wp_get_ability( $name );
	if ( ! $ability instanceof WP_Ability || '' !== bt_mcp_abilities_exclusion( $ability ) ) {
		return bt_mcp_abilities_not_found();
	}
	return $ability;
}

/**
 * Bridge permission check: the ability's own check_permissions() must return
 * exactly true. false, WP_Error, a non-bool and a Throwable are denials.
 *
 * @param WP_Ability $ability Ability.
 * @param mixed      $input   Normalized input.
 * @return array ok (bool), why (allowed, false, wp_error, non_bool, threw).
 */
function bt_mcp_abilities_permission( $ability, $input ) {
	try {
		$result = $ability->check_permissions( $input );
	} catch ( Throwable $e ) {
		return array( 'ok' => false, 'why' => 'threw' );
	}
	if ( true === $result ) {
		return array( 'ok' => true, 'why' => 'allowed' );
	}
	if ( is_wp_error( $result ) ) {
		return array( 'ok' => false, 'why' => 'wp_error' );
	}
	return array( 'ok' => false, 'why' => false === $result ? 'false' : 'non_bool' );
}

/**
 * permission_hint for list rows: a guarded check_permissions( null ). A hint,
 * never a grant.
 *
 * @param WP_Ability $ability Ability.
 * @return string allowed, denied, input_dependent or error.
 */
function bt_mcp_abilities_permission_hint( $ability ) {
	$has_schema = ! empty( $ability->get_input_schema() );
	$check      = bt_mcp_abilities_permission( $ability, null );
	if ( $check['ok'] ) {
		return 'allowed';
	}
	if ( $has_schema ) {
		return 'input_dependent';
	}
	return in_array( $check['why'], array( 'false', 'wp_error' ), true ) ? 'denied' : 'error';
}

/**
 * Shorten text to a maximum length.
 *
 * @param string $text Text.
 * @param int    $max  Characters.
 * @return string
 */
function bt_mcp_abilities_clip( $text, $max ) {
	$text = (string) $text;
	if ( function_exists( 'mb_strlen' ) && function_exists( 'mb_substr' ) ) {
		return mb_strlen( $text ) > $max ? mb_substr( $text, 0, $max - 3 ) . '...' : $text;
	}
	return strlen( $text ) > $max ? substr( $text, 0, $max - 3 ) . '...' : $text;
}

/**
 * List row for one ability.
 *
 * @param WP_Ability $ability Ability.
 * @param bool       $hint    Compute permission_hint.
 * @return array
 */
function bt_mcp_abilities_row( $ability, $hint = true ) {
	$name  = (string) $ability->get_name();
	$class = bt_mcp_abilities_classified( $ability );
	$row   = array(
		'name'             => $name,
		'label'            => (string) $ability->get_label(),
		'description'      => bt_mcp_abilities_clip( $ability->get_description(), BT_MCP_ABILITIES_DESC_MAX ),
		'namespace'        => (string) strtok( $name, '/' ),
		'category'         => (string) $ability->get_category(),
		'action_category'  => bt_mcp_ability_policy_category( $ability, array() ),
		'risk'             => $class['risk'],
		'annotations'      => $class['annotations'],
		'has_input_schema' => ! empty( $ability->get_input_schema() ),
	);
	if ( $hint ) {
		$row['permission_hint'] = bt_mcp_abilities_permission_hint( $ability );
	}
	return $row;
}

/**
 * Gating block: how this mode treats this ability.
 *
 * @param string      $risk    Risk.
 * @param object|null $ability Ability when known.
 * @return array
 */
function bt_mcp_abilities_gating( $risk, $ability = null ) {
	$mode = BT_MCP_Capabilities::mode();
	$g    = array(
		'mode'                => $mode,
		'risk'                => $risk,
		'needs_dry_run_false' => 'read' !== $risk,
		'needs_approval'      => bt_mcp_abilities_needs_approval( $mode, $risk, $ability ),
		'admin_only'          => bt_mcp_abilities_risk_is_destructive( $risk ),
	);
	if ( $ability instanceof WP_Ability ) {
		$policy           = bt_mcp_ability_policy_choice( $ability );
		$g['action_category'] = bt_mcp_ability_policy_category( $ability, array() );
		$g['owner_choice']    = $policy['choice'];
	}
	return $g;
}

/**
 * Refuse arguments outside the tool's input schema (additionalProperties false).
 *
 * @param array  $args    Arguments.
 * @param array  $allowed Allowed keys.
 * @param string $tool    Tool name.
 * @return true|WP_Error
 */
function bt_mcp_abilities_known_args( $args, $allowed, $tool ) {
	$unknown = bt_mcp_unknown_args( $args, $allowed );
	if ( $unknown ) {
		return bt_mcp_abilities_bad_input( 'Unsupported argument(s) for ' . $tool . ': ' . implode( ', ', $unknown ) . '. Accepted: ' . implode( ', ', $allowed ) . '.' );
	}
	return true;
}

/**
 * Everything a wp_run_ability call needs before it may act: arguments,
 * lookup and exclusions, risk, the admin pin, normalize, validate_input,
 * then the bridge permission pre-check (skipped when the input is invalid).
 * Hard refusals return WP_Error; input and permission outcomes are reported
 * so a preview can show them.
 *
 * @param array $args Tool arguments (approval_token allowed, ignored).
 * @return array|WP_Error
 */
function bt_mcp_abilities_prepare( $args ) {
	$guard = bt_mcp_abilities_guard();
	if ( is_wp_error( $guard ) ) {
		return $guard;
	}
	$args  = (array) $args;
	$known = bt_mcp_abilities_known_args( $args, array( 'ability', 'input', 'dry_run', 'approval_token', 'untrusted_ack' ), 'wp_run_ability' );
	if ( is_wp_error( $known ) ) {
		return $known;
	}
	if ( array_key_exists( 'dry_run', $args ) && null !== $args['dry_run'] && ! is_bool( $args['dry_run'] ) ) {
		return bt_mcp_abilities_bad_input( 'dry_run must be true or false.' );
	}
	$has_input = array_key_exists( 'input', $args );
	$input     = $has_input ? $args['input'] : null;
	if ( $has_input ) {
		$encoded = wp_json_encode( $input );
		if ( false === $encoded || null === $encoded ) {
			return bt_mcp_abilities_bad_input( 'input must be JSON-encodable.' );
		}
		if ( strlen( (string) $encoded ) > BT_MCP_ABILITIES_INPUT_MAX ) {
			return bt_mcp_abilities_bad_input( 'input is over 64 KB encoded.' );
		}
	}
	$ability = bt_mcp_abilities_lookup( isset( $args['ability'] ) ? $args['ability'] : null );
	if ( is_wp_error( $ability ) ) {
		return $ability;
	}
	$blocked = bt_mcp_abilities_blocked_error( $args );
	if ( is_wp_error( $blocked ) ) {
		return $blocked;
	}
	$class = bt_mcp_abilities_classified( $ability );
	$risk  = $class['risk'];
	if ( bt_mcp_abilities_risk_is_destructive( $risk ) ) {
		$pin = bt_mcp_abilities_admin_pin( $risk );
		if ( is_wp_error( $pin ) ) {
			return $pin;
		}
	}
	// An empty object for an ability with no input schema means "no input".
	if ( array() === $input && empty( $ability->get_input_schema() ) ) {
		$input = null;
	}
	$dry_run = isset( $args['dry_run'] ) && is_bool( $args['dry_run'] ) ? $args['dry_run'] : 'read' !== $risk;

	$input_error = null;
	$normalized  = $ability->normalize_input( $input );
	if ( is_wp_error( $normalized ) ) {
		$input_error = $normalized;
	} else {
		$valid = $ability->validate_input( $normalized );
		if ( is_wp_error( $valid ) ) {
			$input_error = $valid;
		}
	}
	$permission = array( 'ok' => false, 'why' => 'not_checked' );
	if ( null === $input_error ) {
		$permission = bt_mcp_abilities_permission( $ability, $normalized );
	}
	return array(
		'ability'     => $ability,
		'name'        => (string) $ability->get_name(),
		'risk'        => $risk,
		'annotations' => $class['annotations'],
		'input'       => $input,
		'dry_run'     => $dry_run,
		'input_error' => $input_error,
		'permission'  => $permission,
	);
}

/**
 * Bad-input error carrying core's own reason.
 *
 * @param WP_Error $error Core error.
 * @param string   $risk  Risk.
 * @return WP_Error
 */
function bt_mcp_abilities_input_error( $error, $risk ) {
	return bt_mcp_abilities_bad_input(
		'The ability refused the input: ' . wp_strip_all_tags( (string) $error->get_error_message() ),
		array( 'core_code' => (string) $error->get_error_code(), 'risk' => $risk )
	);
}

/**
 * Forbidden error for a failed permission check.
 *
 * @param string $why  Why.
 * @param string $risk Risk.
 * @return WP_Error
 */
function bt_mcp_abilities_forbidden( $why, $risk ) {
	return new WP_Error( 'bt_mcp_ability_forbidden', 'The ability\'s own permission check refused this user and input. Nothing was run.', array( 'status' => 403, 'executed' => false, 'why' => (string) $why, 'risk' => $risk ) );
}

/**
 * Whether a call is a preview (used by BT_MCP_Risk::is_preview, which skips
 * capture and parking for previews). Read abilities act by default; every
 * other class previews unless dry_run is false. A call that cannot be
 * resolved reads as a preview: it parks nothing and the handler refuses it.
 *
 * @param array $args Arguments.
 * @return bool
 */
function bt_mcp_abilities_is_preview( $args ) {
	$args = (array) $args;
	if ( array_key_exists( 'dry_run', $args ) && null !== $args['dry_run'] ) {
		return true === $args['dry_run'] || ! is_bool( $args['dry_run'] );
	}
	if ( is_wp_error( bt_mcp_abilities_guard() ) ) {
		return true;
	}
	$ability = bt_mcp_abilities_lookup( isset( $args['ability'] ) ? $args['ability'] : null );
	if ( is_wp_error( $ability ) ) {
		return true;
	}
	$class = bt_mcp_abilities_classified( $ability );
	return 'read' !== $class['risk'];
}

/**
 * Sentence every approval prompt for an acting ability carries.
 *
 * @return string
 */
function bt_mcp_abilities_snapshot_hint() {
	return 'Second Shift cannot undo plugin code: take a snapshot first with wp_create_snapshot, then repeat this call.';
}

/**
 * Classifier verdict for an acting wp_run_ability call (BT_MCP_Risk::classify
 * delegates here). Rule ids: AR read, AA additive, AD destructive, AU
 * unknown, AX not resolvable. The call parks when the mode needs approval
 * for its risk (section 6): Safe parks AA, AD and AU; Smart parks AD and AU;
 * YOLO never reaches here (parks() returns first). Only a call that passes
 * the whole pre-flight (pin, input, permission) parks, so a call the ability
 * or the pin would refuse never lands in the queue: it runs on to the
 * handler, which reports the refusal.
 *
 * @param array $args Arguments.
 * @return array verdict, rule, reason, ability_risk.
 */
function bt_mcp_abilities_verdict( $args, $mode = null ) {
	$run = static function ( $rule, $reason, $risk ) {
		return array( 'verdict' => 'run', 'rule' => $rule, 'reason' => $reason, 'ability_risk' => $risk );
	};
	if ( is_wp_error( bt_mcp_abilities_guard() ) ) {
		return $run( 'AX', 'The bridge is off or unavailable; the handler refuses the call.', '' );
	}
	$ability = bt_mcp_abilities_lookup( isset( $args['ability'] ) ? $args['ability'] : null );
	if ( is_wp_error( $ability ) ) {
		return $run( 'AX', 'No such ability; the handler refuses the call.', '' );
	}
	if ( bt_mcp_ability_policy_is_blocked( $ability ) ) {
		$block                  = bt_mcp_ability_verdict( 'block', 'OB', 'blocked by the owner' );
		$block['ability_risk']  = bt_mcp_abilities_classified( $ability )['risk'];
		return $block;
	}
	$risk     = bt_mcp_abilities_classified( $ability )['risk'];
	$decision = bt_mcp_ability_decision( $ability, $args, $mode );
	$decision['ability_risk'] = $risk;
	if ( 'run' === $decision['verdict'] ) {
		return $decision;
	}
	$prep = bt_mcp_abilities_prepare( $args );
	if ( is_wp_error( $prep ) || null !== $prep['input_error'] || ! $prep['permission']['ok'] ) {
		return $run( $decision['rule'], 'Refused before approval; the handler reports why.', $risk );
	}
	return $decision;
}

/**
 * Category of one bridge call (BT_MCP_Capabilities gates). '' when the call
 * does not resolve to a visible ability (the handler refuses it).
 *
 * @param array $args Arguments.
 * @return string
 */
function bt_mcp_abilities_call_category( $args ) {
	if ( is_wp_error( bt_mcp_abilities_guard() ) ) {
		return '';
	}
	$ability = bt_mcp_abilities_lookup( isset( $args['ability'] ) ? $args['ability'] : null );
	return is_wp_error( $ability ) ? '' : bt_mcp_ability_policy_category( $ability, (array) $args );
}

/**
 * Risk class of one bridge call (BT_MCP_Capabilities::call_risk). '' when
 * the call does not resolve to a visible ability (the handler refuses it).
 *
 * @param array $args Arguments.
 * @return string
 */
function bt_mcp_abilities_call_risk( $args ) {
	if ( is_wp_error( bt_mcp_abilities_guard() ) ) {
		return '';
	}
	$ability = bt_mcp_abilities_lookup( isset( $args['ability'] ) ? $args['ability'] : null );
	return is_wp_error( $ability ) ? '' : bt_mcp_abilities_classified( $ability )['risk'];
}

/**
 * Ability rows for bt-mcp/search-tools (`abilities` key; the catalog does
 * not grow per ability). Empty when the bridge is off or unavailable.
 *
 * @param string $q Lowercase keyword ('' = none).
 * @return array
 */
function bt_mcp_abilities_search( $q ) {
	if ( is_wp_error( bt_mcp_abilities_guard() ) || '' === $q ) {
		return array();
	}
	$out = array();
	foreach ( wp_get_abilities() as $ability ) {
		if ( ! $ability instanceof WP_Ability || '' !== bt_mcp_abilities_exclusion( $ability ) || bt_mcp_ability_policy_is_blocked( $ability ) ) {
			continue;
		}
		$hay = strtolower( $ability->get_name() . ' ' . $ability->get_label() . ' ' . $ability->get_description() );
		if ( false === strpos( $hay, $q ) ) {
			continue;
		}
		$out[] = array(
			'name' => (string) $ability->get_name(),
			'via'  => 'wp_run_ability',
			'risk' => bt_mcp_abilities_classified( $ability )['risk'],
		);
		if ( count( $out ) >= 25 ) {
			break;
		}
	}
	return $out;
}

/* ------------------------------------------------------------------ */
/* Handlers                                                            */
/* ------------------------------------------------------------------ */

/**
 * wp_list_abilities: abilities visible through the bridge.
 *
 * @param array $args namespace, category, search, risk, page, per_page.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_list_abilities( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_list_abilities' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$guard = bt_mcp_abilities_guard();
	if ( is_wp_error( $guard ) ) {
		return $guard;
	}
	$args  = (array) $args;
	$known = bt_mcp_abilities_known_args( $args, array( 'namespace', 'category', 'search', 'risk', 'page', 'per_page' ), 'wp_list_abilities' );
	if ( is_wp_error( $known ) ) {
		return $known;
	}
	foreach ( array( 'namespace', 'category' ) as $key ) {
		if ( isset( $args[ $key ] ) && ( ! is_string( $args[ $key ] ) || ! preg_match( '/^[a-z0-9-]+$/', $args[ $key ] ) ) ) {
			return bt_mcp_abilities_bad_input( $key . ' must be lowercase letters, digits and dashes.' );
		}
	}
	if ( isset( $args['search'] ) && ( ! is_string( $args['search'] ) || strlen( $args['search'] ) > 100 ) ) {
		return bt_mcp_abilities_bad_input( 'search must be text of at most 100 characters.' );
	}
	if ( isset( $args['risk'] ) && ! in_array( $args['risk'], array( 'read', 'additive', 'destructive', 'unknown' ), true ) ) {
		return bt_mcp_abilities_bad_input( 'risk must be read, additive, destructive or unknown.' );
	}
	$int = static function ( $key, $default, $min, $max ) use ( $args ) {
		if ( ! isset( $args[ $key ] ) ) {
			return $default;
		}
		$v = $args[ $key ];
		if ( is_string( $v ) && ctype_digit( $v ) ) {
			$v = (int) $v;
		}
		if ( ! is_int( $v ) || $v < $min || $v > $max ) {
			return null;
		}
		return $v;
	};
	$page     = $int( 'page', 1, 1, PHP_INT_MAX );
	$per_page = $int( 'per_page', 50, 1, 100 );
	if ( null === $page || null === $per_page ) {
		return bt_mcp_abilities_bad_input( 'page must be a whole number from 1; per_page from 1 to 100.' );
	}
	$query = array();
	if ( isset( $args['namespace'] ) ) {
		$query['namespace'] = $args['namespace'];
	}
	if ( isset( $args['category'] ) ) {
		$query['category'] = $args['category'];
	}
	$search   = isset( $args['search'] ) ? strtolower( trim( $args['search'] ) ) : '';
	$excluded = array();
	$rows     = array();
	foreach ( wp_get_abilities( $query ) as $ability ) {
		if ( ! $ability instanceof WP_Ability ) {
			continue;
		}
		$why = bt_mcp_abilities_exclusion( $ability );
		if ( '' !== $why ) {
			$excluded[ $why ] = isset( $excluded[ $why ] ) ? $excluded[ $why ] + 1 : 1;
			continue;
		}
		if ( bt_mcp_ability_policy_is_blocked( $ability ) ) {
			continue;
		}
		$risk = bt_mcp_abilities_classified( $ability )['risk'];
		if ( isset( $args['risk'] ) && $risk !== $args['risk'] ) {
			continue;
		}
		if ( '' !== $search && false === strpos( strtolower( $ability->get_name() . ' ' . $ability->get_label() . ' ' . $ability->get_description() ), $search ) ) {
			continue;
		}
		$rows[ (string) $ability->get_name() ] = $ability;
	}
	ksort( $rows );
	ksort( $excluded );
	$total = count( $rows );
	$out   = array();
	foreach ( array_slice( $rows, ( $page - 1 ) * $per_page, $per_page ) as $ability ) {
		$out[] = bt_mcp_abilities_row( $ability );
	}
	return array(
		'abilities' => $out,
		'total'     => $total,
		'page'      => $page,
		'per_page'  => $per_page,
		'excluded'  => (object) $excluded,
		'api'       => array(
			'available'  => true,
			'wp_version' => isset( $GLOBALS['wp_version'] ) ? (string) $GLOBALS['wp_version'] : '',
		),
		'mode'      => BT_MCP_Capabilities::mode(),
	);
}

/**
 * wp_get_ability: one ability with schemas and gating.
 *
 * @param array $args ability.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_get_ability( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_get_ability' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$guard = bt_mcp_abilities_guard();
	if ( is_wp_error( $guard ) ) {
		return $guard;
	}
	$known = bt_mcp_abilities_known_args( $args, array( 'ability' ), 'wp_get_ability' );
	if ( is_wp_error( $known ) ) {
		return $known;
	}
	$ability = bt_mcp_abilities_lookup( isset( $args['ability'] ) ? $args['ability'] : null );
	if ( is_wp_error( $ability ) ) {
		return $ability;
	}
	if ( bt_mcp_ability_policy_is_blocked( $ability ) ) {
		return new WP_Error( 'bt_mcp_owner_blocked', 'This action is blocked by the owner. Nothing was run.', array( 'status' => 403 ) );
	}
	$row  = bt_mcp_abilities_row( $ability );
	$meta = $ability->get_meta();
	return array_merge(
		$row,
		array(
			'input_schema'  => $ability->get_input_schema(),
			'output_schema' => $ability->get_output_schema(),
			'meta_mcp'      => isset( $meta['mcp'] ) && is_array( $meta['mcp'] ) ? $meta['mcp'] : null,
			'gating'        => bt_mcp_abilities_gating( $row['risk'], $ability ),
		)
	);
}

/**
 * Approval token status for the acting shapes of one bridge call: an owner
 * token bound to dry_run false, null or omitted remains valid on a preview
 * and when untrusted_ack is added.
 *
 * @param array $args Call arguments.
 * @return array {present, approved, error, args (matched call args when approved)}
 */
function bt_mcp_abilities_acting_token( $args ) {
	$args    = is_array( $args ) ? $args : array();
	$present = isset( $args['approval_token'] ) && '' !== (string) $args['approval_token'];
	if ( ! $present ) {
		return array( 'present' => false, 'approved' => false, 'error' => null, 'args' => null );
	}
	$error = null;
	foreach ( array( 'explicit', 'default', 'null' ) as $shape ) {
		$acting_args = $args;
		if ( 'explicit' === $shape ) {
			$acting_args['dry_run'] = false;
		} elseif ( 'null' === $shape ) {
			$acting_args['dry_run'] = null;
		} else {
			unset( $acting_args['dry_run'] );
		}
		unset( $acting_args['untrusted_ack'] );
		$check = BT_MCP_Capabilities::check_approval( 'wp_run_ability', $acting_args, '', false );
		if ( ! is_wp_error( $check ) ) {
			return array( 'present' => true, 'approved' => true, 'error' => null, 'args' => $acting_args );
		}
		if ( null === $error || ( 'bt_mcp_approval_invalid' === (string) $error->get_error_code() && 'bt_mcp_approval_invalid' !== (string) $check->get_error_code() ) ) {
			$error = $check;
		}
	}
	return array( 'present' => true, 'approved' => false, 'error' => $error, 'args' => null );
}

/**
 * Whether the acting call for a previewed ability would need approval.
 *
 * @param array $args Call arguments.
 * @return bool
 */
function bt_mcp_abilities_preview_needs_approval( $args ) {
	$ability = bt_mcp_abilities_lookup( isset( $args['ability'] ) ? $args['ability'] : null );
	if ( is_wp_error( $ability ) ) {
		return false;
	}
	$risk = bt_mcp_abilities_classified( $ability )['risk'];
	return bt_mcp_abilities_needs_approval( BT_MCP_Capabilities::mode(), $risk, $ability, $args );
}

/**
 * wp_run_ability: preview (dry_run) or run one ability through
 * $ability->execute(). The registry has already applied gates 1, 2, 2b and
 * the mode (parking or approval token) before this runs.
 *
 * @param array $args ability, input, dry_run, approval_token.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_run_ability( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_run_ability' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$prep = bt_mcp_abilities_prepare( $args );
	if ( is_wp_error( $prep ) ) {
		return $prep;
	}
	$risk = $prep['risk'];
	$mode = BT_MCP_Capabilities::mode();
	if ( $prep['dry_run'] ) {
		$taint     = class_exists( 'BT_MCP_Registry' ) ? BT_MCP_Registry::untrusted_taint() : array();
		$permitted = null === $prep['input_error'] && $prep['permission']['ok'];
		$token     = bt_mcp_abilities_acting_token( $args );
		$approved  = $token['approved'];
		// A call refused for bad input or permission never parks, so the
		// preview reports the same answer as the acting call would get.
		$needs_approval = ( $permitted && ! $approved ) ? bt_mcp_abilities_needs_approval( $mode, $risk, $prep['ability'], $args ) : false;
		if ( $token['present'] && ! $approved && $permitted && $needs_approval && is_wp_error( $token['error'] ) ) {
			// An invalid token makes the acting call refuse, not wait.
			return $token['error'];
		}
		// The taint gate only applies to a call that would actually run.
		$ack            = isset( $args['untrusted_ack'] ) ? $args['untrusted_ack'] : null;
		$ack_ok         = ! empty( $taint ) && class_exists( 'BT_MCP_Registry' ) && BT_MCP_Registry::untrusted_ack_ok( $ack, $taint );
		$ack_required   = ! $needs_approval && ! $approved && ! empty( $taint ) && BT_MCP_Capabilities::needs_untrusted_ack( 'wp_run_ability', $args ) && ! $ack_ok;
		$out            = array(
			'ability'             => $prep['name'],
			'risk'                => $risk,
			'executed'            => false,
			'dry_run'             => true,
			'input_valid'         => null === $prep['input_error'],
			'permitted'           => $prep['permission']['ok'],
			'would_need_approval' => $needs_approval,
			'untrusted_ack_required' => $ack_required,
			'admin_only'          => bt_mcp_abilities_risk_is_destructive( $risk ),
			'mode'                => $mode,
		);
		if ( null !== $prep['input_error'] ) {
			$out['input_error'] = array(
				'code'    => (string) $prep['input_error']->get_error_code(),
				'message' => wp_strip_all_tags( (string) $prep['input_error']->get_error_message() ),
			);
		}
		if ( 'read' !== $risk ) {
			$out['next'] = 'Send dry_run false to act.' . ( bt_mcp_abilities_risk_is_destructive( $risk ) ? ' ' . bt_mcp_abilities_snapshot_hint() : '' );
		}
		return $out;
	}
	if ( null !== $prep['input_error'] ) {
		return bt_mcp_abilities_input_error( $prep['input_error'], $risk );
	}
	if ( ! $prep['permission']['ok'] ) {
		return bt_mcp_abilities_forbidden( $prep['permission']['why'], $risk );
	}

	$ability    = $prep['ability'];
	$name       = $prep['name'];
	$idempotent = $prep['annotations']['idempotent'];
	$started    = false;
	$guard      = null;
	$category   = bt_mcp_ability_policy_category( $ability, array( 'ability' => $name, 'input' => $prep['input'] ) );
	if ( in_array( $category, array( 'settings', 'code' ), true ) && class_exists( 'BT_MCP_Ability_Owner' ) ) {
		$input = is_array( $prep['input'] ) ? $prep['input'] : array();
		$undo  = BT_MCP_Ability_Owner::undo_for( $name, $input );
		$opts  = array( 'target' => $name, 'needs_second' => true );
		if ( 'wpcode/set-snippet-status' === $name && array_key_exists( 'active', $input ) && ! $input['active'] ) {
			// Switching a snippet off is a repair, not a change to guard.
			$opts['repair'] = true;
		} elseif ( 'code' === $category ) {
			$opts['revert_on_timeout'] = true;
		}
		$guard = BT_MCP_Change_Guard::begin_change( 'wp_run_ability', $undo, $opts );
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}
	}
	// Observation only: marks that core reached this ability's callback, so
	// `executed` is honest. Not a permission, pre-execute or capability hook.
	$watch = static function ( $ability_name ) use ( $name, &$started ) {
		if ( $ability_name === $name ) {
			$started = true;
		}
	};
	add_action( 'wp_before_execute_ability', $watch, 10, 1 );
	$t0 = microtime( true );
	try {
		$result = $ability->execute( $prep['input'] );
	} finally {
		remove_action( 'wp_before_execute_ability', $watch, 10 );
	}
	$ms    = (int) round( ( microtime( true ) - $t0 ) * 1000 );
	$retry = true === $idempotent ? 'idempotent: true, safe to repeat' : 'idempotent: false, do not repeat blindly';
	if ( $guard && ! $started ) {
		BT_MCP_Change_Guard::cancel_change( $guard );
		$guard = null;
	} elseif ( $guard ) {
		if ( is_array( $result ) && isset( $result['id'] ) && isset( $guard['marker']['undo']['action'] ) && in_array( $guard['marker']['undo']['action'], array( 'wpcode_off', 'wpcode_on' ), true ) && empty( $guard['marker']['undo']['id'] ) ) {
			$undo             = $guard['marker']['undo'];
			$undo['id']       = (int) $result['id'];
			$guard            = BT_MCP_Change_Guard::update_undo( $guard, $undo );
		}
		$health = BT_MCP_Change_Guard::finish_change( $guard );
		if ( is_wp_error( $health ) ) {
			return $health;
		}
	}

	if ( is_wp_error( $result ) ) {
		$core = (string) $result->get_error_code();
		if ( ! $started && in_array( $core, array( 'ability_invalid_input', 'ability_missing_input_schema' ), true ) ) {
			return bt_mcp_abilities_input_error( $result, $risk );
		}
		if ( ! $started && 'ability_invalid_permissions' === $core ) {
			return bt_mcp_abilities_forbidden( 'core', $risk );
		}
		$data = array(
			'status'       => 502,
			'executed'     => true,
			'ability'      => $name,
			'risk'         => $risk,
			'ability_code' => $core,
			'idempotent'   => $idempotent,
			'retry'        => $retry,
			'duration_ms'  => $ms,
		);
		if ( 'ability_invalid_output' === $core ) {
			return new WP_Error( 'bt_mcp_ability_bad_output', 'The ability ran, then its output failed its own output schema. Its effects may have happened.', $data );
		}
		return new WP_Error( 'bt_mcp_ability_failed', 'The ability returned an error (' . $core . '): ' . bt_mcp_abilities_clip( wp_strip_all_tags( (string) $result->get_error_message() ), 300 ) . ' Its effects may have happened.', $data );
	}

	$redacted = 0;
	$clean    = BT_MCP_Undo::redact( $result, $redacted );
	$json     = wp_json_encode( $clean );
	if ( false === $json || null === $json ) {
		return new WP_Error(
			'bt_mcp_ability_bad_output',
			'The ability ran, but its result cannot be encoded as JSON. Its effects may have happened.',
			array(
				'status'      => 502,
				'executed'    => true,
				'ability'     => $name,
				'risk'        => $risk,
				'idempotent'  => $idempotent,
				'retry'       => $retry,
				'duration_ms' => $ms,
			)
		);
	}
	$bytes     = strlen( (string) $json );
	$truncated = $bytes > BT_MCP_ABILITIES_RESULT_MAX;
	$out       = array(
		'ability'          => $name,
		'risk'             => $risk,
		'executed'         => true,
		'result'           => $truncated ? substr( (string) $json, 0, BT_MCP_ABILITIES_RESULT_MAX ) : $clean,
		'result_bytes'     => $bytes,
		'result_truncated' => $truncated,
		'redacted_keys'    => (int) $redacted,
		'idempotent'       => $idempotent,
		'retry'            => $retry,
		'duration_ms'      => $ms,
		'mode'             => $mode,
	);
	return isset( $health ) && is_array( $health ) ? array_merge( $out, $health ) : $out;
}

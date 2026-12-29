<?php
/**
 * Per-ability owner policy (Run, Ask or Block), category classification and
 * the default decision table for abilities from other plugins.
 *
 * Only the owner's own choices are stored (option bt_mcp_ability_policy,
 * not autoloaded). Defaults are worked out live from the category table and
 * the ability's own annotations.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Option holding the owner's Run / Ask / Block choices. */
const BT_MCP_ABILITY_POLICY_OPTION = 'bt_mcp_ability_policy';

/** Short-lived atomic lock so two saves cannot both pass the freshness check. */
const BT_MCP_ABILITY_POLICY_LOCK = 'bt_mcp_ability_policy_lock';

/**
 * Take the atomic save lock, reclaiming an expired one.
 *
 * @return string|WP_Error Owner token for this lock, or a refusal.
 */
function bt_mcp_ability_policy_lock_acquire() {
	$token = bin2hex( random_bytes( 8 ) );
	if ( ! add_option( BT_MCP_ABILITY_POLICY_LOCK, array( 'token' => $token, 'at' => time() ), '', false ) ) {
		$held = get_option( BT_MCP_ABILITY_POLICY_LOCK, null );
		$at   = is_array( $held ) && isset( $held['at'] ) ? (int) $held['at'] : ( is_numeric( $held ) ? (int) $held : 0 );
		if ( $at < 1 || $at < time() - 60 ) {
			delete_option( BT_MCP_ABILITY_POLICY_LOCK );
		}
		if ( ! add_option( BT_MCP_ABILITY_POLICY_LOCK, array( 'token' => $token, 'at' => time() ), '', false ) ) {
			return new WP_Error( 'bt_mcp_policy_busy', 'Another save of this page is in progress. Reload the page and try again.' );
		}
	}
	return $token;
}

/**
 * Whether this request still owns the save lock: a save paused past the
 * expiry must not write over the one that reclaimed it.
 *
 * @param string $token Owner token from acquire.
 * @return bool
 */
function bt_mcp_ability_policy_lock_owned( $token ) {
	$held = get_option( BT_MCP_ABILITY_POLICY_LOCK, null );
	return is_string( $token ) && '' !== $token && is_array( $held ) && isset( $held['token'] ) && hash_equals( (string) $held['token'], $token );
}

/**
 * Release the save lock only when this request owns it.
 *
 * @param string $token Owner token from acquire.
 */
function bt_mcp_ability_policy_lock_release( $token = '' ) {
	$held       = get_option( BT_MCP_ABILITY_POLICY_LOCK, null );
	$held_token = is_array( $held ) && isset( $held['token'] ) ? (string) $held['token'] : '';
	if ( '' === $token || ( '' !== $held_token && hash_equals( $held_token, $token ) ) ) {
		delete_option( BT_MCP_ABILITY_POLICY_LOCK );
	}
}

/**
 * The eight action categories an ability can belong to.
 *
 * @return string[]
 */
function bt_mcp_ability_categories() {
	return array( 'read', 'content', 'settings', 'code', 'users', 'user_delete', 'money', 'email' );
}

/**
 * The shipped category table: ability name => category (or a callback for
 * an input-dependent category) plus the file and line that proves it.
 *
 * @return array
 */
function bt_mcp_ability_category_table() {
	if ( isset( $GLOBALS['bt_mcp_ability_category_table_override'] ) && is_array( $GLOBALS['bt_mcp_ability_category_table_override'] ) ) {
		return $GLOBALS['bt_mcp_ability_category_table_override'];
	}
	static $table = null;
	if ( null === $table ) {
		$file  = BT_MCP_DIR . 'includes/data/ability-categories.php';
		$table = file_exists( $file ) ? (array) require $file : array();
	}
	return $table;
}

/**
 * Split text into lowercase words on hyphens, underscores, slashes, other
 * separators and camelCase boundaries.
 *
 * @param string $text Text.
 * @return string[]
 */
function bt_mcp_ability_words( $text ) {
	$text = preg_replace( '/([A-Z]+)([A-Z][a-z])/', '$1 $2', (string) $text );
	$text = preg_replace( '/([a-z0-9])([A-Z])/', '$1 $2', $text );
	$text = strtolower( $text );
	$raw  = preg_split( '/[^a-z0-9]+/', $text );
	return array_values( array_filter( (array) $raw, 'strlen' ) );
}

/**
 * Whether any token matches a word, allowing a plain plural.
 *
 * @param string[] $tokens Tokens.
 * @param string[] $words  Root words.
 * @return bool
 */
function bt_mcp_ability_has_words( $tokens, $words ) {
	foreach ( $tokens as $token ) {
		foreach ( $words as $word ) {
			if ( $token === $word || $token === $word . 's' || $token === $word . 'es' ) {
				return true;
			}
			if ( 'y' === substr( $word, -1 ) && $token === substr( $word, 0, -1 ) . 'ies' ) {
				return true;
			}
		}
	}
	return false;
}

/**
 * Whether a description contains a phrase that really changes or deletes
 * WordPress users, roles, capabilities, passwords or logins.
 *
 * Plain mentions of "user" (such as "ask the user" or "user-agent") do not
 * match; the description must pair a delete or change verb with a user noun.
 *
 * @param string $description Ability description.
 * @return string 'user_delete', 'users', or ''.
 */
function bt_mcp_ability_desc_user_category( $description ) {
	$text = strtolower( preg_replace( '/[\'’]s\b/u', '', (string) $description ) );
	$mod  = '(?:\s+(?:a|an|the|new|existing|selected|specified|target|wordpress|wp|site|another|any|admin|administrator|user|users|member|members|account|accounts|their|his|her)){0,3}';
	$del  = '\b(?:delete|deletes|deleting|remove|removes|removing|erase|erases|erasing|drop|drops|dropping|destroy|destroys|destroying|purge|purges|purging)\b';
	$chg  = '\b(?:create|creates|creating|add|adds|adding|register|registers|registering|invite|invites|inviting|update|updates|updating|edit|edits|editing|modify|modifies|modifying|change|changes|changing|set|sets|setting|reset|resets|resetting|assign|assigns|assigning|grant|grants|granting|revoke|revokes|revoking|promote|promotes|promoting|demote|demotes|demoting|elevate|elevates|elevating|impersonate|impersonates|impersonating|suspend|suspends|lock|locks|unlock|unlocks)\b';
	$unoun = '\b(?:user|users|member|members|account|accounts|administrator|administrators|admin|admins)\b';
	$anoun = '\b(?:user|users|role|roles|capability|capabilities|password|passwords|login|logins|member|members|account|accounts|administrator|administrators|admin|admins|permission|permissions)\b';
	if ( preg_match( '/' . $del . $mod . '\s+' . $unoun . '/', $text ) ) {
		return 'user_delete';
	}
	if ( preg_match( '/' . $chg . $mod . '\s+' . $anoun . '/', $text ) ) {
		return 'users';
	}
	if ( preg_match( '/\b(?:promote|demote|elevate)\w*\b.{0,30}\b(?:admin|administrator|role|user)\b/', $text ) ) {
		return 'users';
	}
	return '';
}

/**
 * Whether a description contains an action phrase that moves money.
 *
 * @param string $description Ability description.
 * @return bool
 */
function bt_mcp_ability_desc_money( $description ) {
	$text = strtolower( preg_replace( '/[\'’]s\b/u', '', (string) $description ) );
	$mod  = '(?:\s+(?:a|an|the|new|existing|selected|specified|customer|order|store|woocommerce|stripe|paypal)){0,3}';
	$verb = '\b(?:refund|refunds|refunding|charge|charges|charging|bill|bills|billing|collect|collects|collecting|capture|captures|capturing|void|voids|voiding|payout|pay|pays|paying|issue|issues|issuing|create|creates|creating|update|updates|updating|delete|deletes|deleting|modify|modifies|modifying|process|processes|processing)\b';
	$noun = '\b(?:refund|refunds|payment|payments|payout|payouts|charge|charges|invoice|invoices|subscription|subscriptions|payment\s+gateway|payment\s+gateways|tax\s+rate|tax\s+rates|coupon|coupons|transaction|transactions)\b';
	return 1 === preg_match( '/' . $verb . $mod . '\s+' . $noun . '/', $text );
}

/**
 * Whether a description contains an action phrase that runs or changes code.
 *
 * SEO "snippet variables" (title/meta placeholders) and conditional prose like
 * "if code on the site" are not code execution or snippet management.
 *
 * @param string $description Ability description.
 * @return bool
 */
function bt_mcp_ability_desc_code( $description ) {
	$text = strtolower( preg_replace( '/[\'’]s\b/u', '', (string) $description ) );
	$text = (string) preg_replace( '/\bsnippet\s+variables?\b/', '', $text );
	$mod  = '(?:\s+(?:a|an|the|new|existing|custom|arbitrary|raw|active|inactive|php|js|javascript|code)){0,3}';
	$verb = '\b(?:run|runs|running|execute|executes|executing|eval|evaluate|evaluates|evaluating|inject|injects|injecting|create|creates|creating|add|adds|adding|update|updates|updating|edit|edits|editing|save|saves|saving|activate|activates|activating|enable|enables|enabling)\b';
	$noun = '\b(?:php|php\s+code|code\s+snippet|code\s+snippets|snippet|snippets|custom\s+code|script|scripts|javascript)\b';
	return 1 === preg_match( '/' . $verb . $mod . '\s+' . $noun . '/', $text );
}

/**
 * Whether a description contains an action phrase that sends email.
 *
 * @param string $description Ability description.
 * @return bool
 */
function bt_mcp_ability_desc_email( $description ) {
	$text = strtolower( preg_replace( '/[\'’]s\b/u', '', (string) $description ) );
	if ( false !== strpos( $text, 'only supports email action' ) ) {
		return true;
	}
	$mod  = '(?:\s+(?:a|an|the|new|existing|transactional|order|customer|admin|confirmation|notification|marketing|email|mail)){0,3}';
	$verb = '\b(?:send|sends|sending|emails|emailing|mails|mailing|dispatch|dispatches|dispatching|deliver|delivers|delivering|trigger|triggers|triggering|process|processes|processing|broadcast|broadcasts|broadcasting|notify|notifies|notifying)\b';
	$noun = '\b(?:email|emails|email\s+action|email\s+actions|mail|newsletter|newsletters|campaign|campaigns|notification|notifications|customer|customers|recipient|recipients|subscriber|subscribers)\b';
	return 1 === preg_match( '/' . $verb . $mod . '\s+' . $noun . '/', $text );
}

/**
 * Whether a description contains an action phrase that changes settings.
 *
 * @param string $description Ability description.
 * @return bool
 */
function bt_mcp_ability_desc_settings( $description ) {
	$text = strtolower( preg_replace( '/[\'’]s\b/u', '', (string) $description ) );
	$mod  = '(?:[\s\-]+[a-z0-9.]+){0,6}';
	$verb = '\b(?:update|updates|updating|change|changes|changing|modify|modifies|modifying|set|sets|setting|save|saves|saving|configure|configures|configuring|enable|enables|enabling|disable|disables|disabling|toggle|toggles|toggling|reset|resets|resetting)\b';
	$noun = '\b(?:setting|settings|option|options|configuration|configurations|feature|features|robots\.txt)\b';
	return 1 === preg_match( '/' . $verb . $mod . '\s+' . $noun . '/', $text );
}

/**
 * Category from keywords in the name, label and description. Only ever
 * makes an unlisted ability stricter than content.
 *
 * Single words are checked against name and label only; the description is
 * matched only for action phrases (verb + noun) so prose examples, warnings
 * and explanations do not misclassify unrelated actions.
 *
 * @param string $name        Ability name.
 * @param string $label       Label.
 * @param string $description Description.
 * @return string
 */
function bt_mcp_ability_keyword_category( $name, $label, $description ) {
	$head = array_values( array_unique( array_merge(
		bt_mcp_ability_words( $name ),
		bt_mcp_ability_words( $label )
	) ) );
	$user_words   = array( 'user', 'role', 'capability', 'password', 'login', 'member', 'account' );
	$delete_words = array( 'delete', 'remove', 'erase', 'drop', 'destroy' );
	$money_words  = array( 'refund', 'payment', 'payout', 'charge', 'invoice', 'subscription', 'gateway' );
	$email_words  = array( 'email', 'mail', 'send', 'campaign', 'notify', 'newsletter' );
	$set_words    = array( 'setting', 'option', 'configure' );
	$is_money     = bt_mcp_ability_has_words( $head, $money_words ) || bt_mcp_ability_desc_money( $description );
	// A snippet-management ability is code whatever its description mentions,
	// so the snippet scan runs on the code it saves or switches on.
	if ( bt_mcp_ability_has_words( $head, array( 'snippet' ) ) && ! $is_money ) {
		return 'code';
	}
	$desc_user = bt_mcp_ability_desc_user_category( $description );
	if ( bt_mcp_ability_has_words( $head, $user_words ) ) {
		if ( bt_mcp_ability_has_words( $head, $delete_words ) || 'user_delete' === $desc_user ) {
			return 'user_delete';
		}
		return 'users';
	}
	if ( '' !== $desc_user ) {
		return $desc_user;
	}
	if ( $is_money ) {
		return 'money';
	}
	if ( bt_mcp_ability_has_words( $head, array( 'php', 'snippet', 'script', 'eval' ) ) || bt_mcp_ability_desc_code( $description ) ) {
		return 'code';
	}
	if ( bt_mcp_ability_has_words( $head, $email_words ) || bt_mcp_ability_desc_email( $description ) ) {
		return 'email';
	}
	if ( bt_mcp_ability_has_words( $head, array( 'code' ) ) ) {
		return 'code';
	}
	if ( bt_mcp_ability_has_words( $head, $set_words ) || bt_mcp_ability_desc_settings( $description ) ) {
		return 'settings';
	}
	return 'content';
}

/**
 * Category for one ability: the shipped table first (overrides the label in
 * both directions), then a read-only label (read ends the search), then
 * keywords.
 *
 * @param string $name        Ability name.
 * @param string $label       Label.
 * @param string $description Description.
 * @param string $risk        read, additive, destructive or unknown.
 * @param mixed  $input       Ability input when known.
 * @return string
 */
function bt_mcp_ability_action_category( $name, $label, $description, $risk, $input = null ) {
	$table = bt_mcp_ability_category_table();
	if ( isset( $table[ $name ] ) ) {
		$entry = $table[ $name ];
		if ( is_array( $entry ) && isset( $entry['callback'] ) && is_string( $entry['callback'] ) && function_exists( $entry['callback'] ) ) {
			$category = call_user_func( $entry['callback'], $input );
			if ( in_array( $category, bt_mcp_ability_categories(), true ) ) {
				return $category;
			}
			return 'settings';
		}
		if ( is_array( $entry ) && isset( $entry['category'] ) && in_array( $entry['category'], bt_mcp_ability_categories(), true ) ) {
			return $entry['category'];
		}
		if ( is_string( $entry ) && in_array( $entry, bt_mcp_ability_categories(), true ) ) {
			return $entry;
		}
	}
	if ( 'read' === $risk ) {
		return 'read';
	}
	return bt_mcp_ability_keyword_category( $name, $label, $description );
}

/**
 * Conditional category for woocommerce/order-add-note: a note the customer
 * can see goes to email, a private note is content. Unknown input is treated
 * as the stricter email category.
 *
 * @param mixed $input Ability input.
 * @return string
 */
function bt_mcp_ability_category_order_add_note( $input ) {
	if ( ! is_array( $input ) ) {
		return 'email';
	}
	return ! empty( $input['customer_note'] ) ? 'email' : 'content';
}

/**
 * Conditional category for woocommerce/settings-update: email settings groups
 * (email, email_*) go to email because they can switch on or rewrite store
 * emails; other groups are settings. Unknown input is treated as email.
 *
 * @param mixed $input Ability input.
 * @return string
 */
function bt_mcp_ability_category_wc_settings_update( $input ) {
	if ( ! is_array( $input ) || ! isset( $input['group'] ) || ! is_string( $input['group'] ) || '' === trim( $input['group'] ) ) {
		return 'email';
	}
	$group = strtolower( trim( $input['group'] ) );
	if ( 'email' === $group || 0 === strpos( $group, 'email_' ) ) {
		return 'email';
	}
	return 'settings';
}

/**
 * Fingerprint of the ability's annotations and input schema. A Run choice
 * falls back to Ask when this changes.
 *
 * @param mixed $annotations  Raw annotations.
 * @param mixed $input_schema Input schema.
 * @return string
 */
function bt_mcp_ability_fingerprint_value( $annotations, $input_schema ) {
	return hash(
		'sha256',
		(string) wp_json_encode(
			array(
				'annotations'  => $annotations,
				'input_schema' => $input_schema,
			)
		)
	);
}

/**
 * Fingerprint for a WP_Ability.
 *
 * @param object $ability Ability.
 * @return string
 */
function bt_mcp_ability_fingerprint( $ability ) {
	$meta = $ability->get_meta();
	$ann  = is_array( $meta ) && array_key_exists( 'annotations', $meta ) ? $meta['annotations'] : null;
	return bt_mcp_ability_fingerprint_value( $ann, $ability->get_input_schema() );
}

/**
 * Stored policy rows, cleaned to the documented shape.
 *
 * @return array
 */
function bt_mcp_ability_policy_stored() {
	$raw  = get_option( BT_MCP_ABILITY_POLICY_OPTION, array() );
	$out  = array();
	$rows = is_array( $raw ) ? $raw : array();
	foreach ( $rows as $name => $row ) {
		if ( ! is_string( $name ) || ! is_array( $row ) || empty( $row['choice'] ) ) {
			continue;
		}
		if ( ! in_array( $row['choice'], array( 'run', 'ask', 'block' ), true ) ) {
			continue;
		}
		$out[ $name ] = array(
			'choice'      => (string) $row['choice'],
			'fingerprint' => isset( $row['fingerprint'] ) ? (string) $row['fingerprint'] : '',
			'set_by'      => isset( $row['set_by'] ) ? (int) $row['set_by'] : 0,
			'set_at'      => isset( $row['set_at'] ) ? (int) $row['set_at'] : 0,
		);
	}
	return $out;
}

/**
 * The owner's effective choice for one ability and whether a stored Run
 * fell back to Ask because the fingerprint changed.
 *
 * @param object $ability Ability.
 * @return array {choice, changed, stored}
 */
function bt_mcp_ability_policy_choice( $ability, $rows = null ) {
	$name  = (string) $ability->get_name();
	$rows  = is_array( $rows ) ? $rows : bt_mcp_ability_policy_stored();
	if ( ! isset( $rows[ $name ] ) ) {
		return array( 'choice' => '', 'changed' => false, 'stored' => '' );
	}
	$row = $rows[ $name ];
	if ( 'run' === $row['choice'] ) {
		if ( '' !== $row['fingerprint'] && ! hash_equals( $row['fingerprint'], bt_mcp_ability_fingerprint( $ability ) ) ) {
			return array( 'choice' => 'ask', 'changed' => true, 'stored' => 'run' );
		}
	}
	return array( 'choice' => $row['choice'], 'changed' => false, 'stored' => $row['choice'] );
}

/**
 * Whether the owner set this ability to Block. Block is not affected by a
 * fingerprint change.
 *
 * @param object $ability Ability.
 * @return bool
 */
function bt_mcp_ability_policy_is_blocked( $ability ) {
	$rows = bt_mcp_ability_policy_stored();
	$name = (string) $ability->get_name();
	return isset( $rows[ $name ]['choice'] ) && 'block' === $rows[ $name ]['choice'];
}

/**
 * The input a call will execute with before any normalization filter runs:
 * the submitted input, or the schema default when input is omitted.
 *
 * @param object $ability Ability.
 * @param array  $args    Call arguments.
 * @return mixed
 */
function bt_mcp_ability_static_input( $ability, $args ) {
	$has    = is_array( $args ) && array_key_exists( 'input', $args );
	$input  = $has ? $args['input'] : null;
	$schema = $ability->get_input_schema();
	if ( null === $input && is_array( $schema ) && array_key_exists( 'default', $schema ) ) {
		$input = $schema['default'];
	}
	return $input;
}

/**
 * The input core will normalize for a call (defaults and filters), or null
 * when the call cannot be normalized.
 *
 * @param object $ability Ability.
 * @param array  $args    Call arguments.
 * @return mixed
 */
function bt_mcp_ability_normalized_input( $ability, $args ) {
	$input = bt_mcp_ability_static_input( $ability, $args );
	if ( empty( $ability->get_input_schema() ) ) {
		return $input;
	}
	try {
		$normalized = $ability->normalize_input( $input );
		return is_wp_error( $normalized ) ? null : $normalized;
	} catch ( Throwable $e ) {
		return null;
	}
}

/**
 * Category for a WP_Ability call.
 *
 * @param object $ability Ability.
 * @param array  $args    Tool arguments (input read when present).
 * @return string
 */
function bt_mcp_ability_policy_category( $ability, $args = array() ) {
	$class    = bt_mcp_abilities_classified( $ability );
	$filtered = ! empty( $ability->get_input_schema() ) && function_exists( 'has_filter' ) && has_filter( 'wp_ability_normalize_input' );
	if ( $filtered ) {
		// A normalization filter can return a different value when core
		// runs the ability, so the input-dependent answer cannot be
		// trusted; null makes the category callback pick the stricter one.
		$input = null;
	} else {
		$input = bt_mcp_ability_normalized_input( $ability, $args );
	}
	return bt_mcp_ability_action_category(
		(string) $ability->get_name(),
		(string) $ability->get_label(),
		(string) $ability->get_description(),
		$class['risk'],
		$input
	);
}

/**
 * Existing classifier rule id for a risk class.
 *
 * @param string $risk Risk.
 * @return string
 */
function bt_mcp_ability_risk_rule( $risk ) {
	$ids = array(
		'read'        => 'AR',
		'additive'    => 'AA',
		'destructive' => 'AD',
		'unknown'     => 'AU',
	);
	return isset( $ids[ $risk ] ) ? $ids[ $risk ] : 'AU';
}

/**
 * Live default for a category in one mode (no owner choice): run or wait.
 *
 * @param string $category Category.
 * @param string $risk     Risk.
 * @param string $mode     safe, smart or yolo.
 * @return string run or wait.
 */
function bt_mcp_ability_default_action( $category, $risk, $mode ) {
	if ( 'read' === $category ) {
		return 'run';
	}
	if ( 'content' === $category ) {
		if ( 'safe' === $mode ) {
			return 'wait';
		}
		if ( 'smart' === $mode && 'additive' !== $risk ) {
			return 'wait';
		}
		return 'run';
	}
	if ( 'settings' === $category || 'code' === $category ) {
		return 'yolo' === $mode ? 'run' : 'wait';
	}
	return 'wait';
}

/**
 * Build a verdict array for an ability decision.
 *
 * @param string $verdict run, park or block.
 * @param string $rule    Rule id.
 * @param string $reason  Plain reason.
 * @param bool   $hard    Applies in YOLO too.
 * @return array
 */
function bt_mcp_ability_verdict( $verdict, $rule, $reason, $hard = false ) {
	return array(
		'verdict' => $verdict,
		'rule'    => $rule,
		'reason'  => $reason,
		'hard'    => (bool) $hard,
	);
}

/**
 * Whether a non-read ability call names or normalizes to one of Second
 * Shift's own settings, including a schema default or a normalization filter.
 *
 * @param object $ability  Ability.
 * @param string $category Action category.
 * @param array  $args     Call arguments.
 * @return bool
 */
function bt_mcp_ability_touches_own_settings( $ability, $category, $args ) {
	$static = bt_mcp_ability_static_input( $ability, $args );
	if ( bt_mcp_ability_input_touches_own_settings( array( 'input' => $static ) ) ) {
		return true;
	}
	if ( empty( $ability->get_input_schema() ) ) {
		return false;
	}
	$filtered = function_exists( 'has_filter' ) && has_filter( 'wp_ability_normalize_input' );
	$seen     = array();
	// Call normalization a few times when a filter is attached: if the value
	// can change between checks and execution, fail closed as H2.
	for ( $i = 0; $i < ( $filtered ? 3 : 1 ); $i++ ) {
		try {
			$normalized = $ability->normalize_input( $static );
		} catch ( Throwable $e ) {
			continue;
		}
		if ( is_wp_error( $normalized ) ) {
			continue;
		}
		if ( bt_mcp_ability_input_touches_own_settings( array( 'input' => $normalized ) ) ) {
			return true;
		}
		$seen[] = (string) wp_json_encode( $normalized );
	}
	return $filtered && count( array_unique( $seen ) ) > 1;
}

/**
 * The decision for one ability call: Block, hard stops, owner Ask,
 * owner Run, money/email stops, then the live defaults.
 *
 * @param object $ability Ability.
 * @param array  $args    Call arguments.
 * @return array verdict, rule, reason, hard, action_category, owner_choice.
 */
function bt_mcp_ability_decision( $ability, $args, $mode = null ) {
	$args     = is_array( $args ) ? $args : array();
	$name     = (string) $ability->get_name();
	$class    = bt_mcp_abilities_classified( $ability );
	$risk     = $class['risk'];
	$category = bt_mcp_ability_policy_category( $ability, $args );
	$policy   = bt_mcp_ability_policy_choice( $ability );
	$choice   = $policy['choice'];
	$mode     = null === $mode ? BT_MCP_Capabilities::mode() : (string) $mode;

	$out = function ( $verdict, $rule, $reason, $hard = false ) use ( $category, $choice ) {
		$v                      = bt_mcp_ability_verdict( $verdict, $rule, $reason, $hard );
		$v['action_category']   = $category;
		$v['owner_choice']      = $choice;
		return $v;
	};
	if ( 'block' === $choice ) {
		return $out( 'block', 'OB', 'blocked by the owner' );
	}
	if ( 'user_delete' === $category ) {
		return $out( 'park', 'H1', 'Deleting a user waits for the owner in every mode, including YOLO. One approval covers this call only.', true );
	}
	if ( 'users' === $category ) {
		return $out( 'park', 'H5', 'Actions that change users, roles, passwords or logins wait for the owner in every mode, including YOLO. One approval covers this call only.', true );
	}
	if ( bt_mcp_ability_touches_own_settings( $ability, $category, $args ) ) {
		return $out( 'park', 'H2', 'Changing Second Shift\'s own settings waits for the owner in every mode, including YOLO. One approval covers this call only.', true );
	}
	if ( 'code' === $category && class_exists( 'BT_MCP_Snippet_Check' ) ) {
		$stop = BT_MCP_Snippet_Check::ability_stop( $ability, $args );
		if ( null !== $stop ) {
			return $out( 'park', 'B6', $stop, true );
		}
	}
	if ( 'ask' === $choice ) {
		return $out( 'park', 'OA', 'The owner set this action to Ask, so it waits in every mode, including YOLO. One approval covers this call only.', true );
	}
	if ( 'run' === $choice ) {
		return $out( 'run', 'C', 'The owner set this action to Run.' );
	}
	if ( 'money' === $category ) {
		return $out( 'park', 'H3', 'Money actions wait for the owner in every mode, including YOLO. One approval covers this call only.', true );
	}
	$email_switch_on = class_exists( 'BT_MCP_Mail_File_Switches' ) && BT_MCP_Mail_File_Switches::is_on( 'customer_email' );
	if ( 'email' === $category && ! $email_switch_on ) {
		return $out( 'park', 'H4', 'Email actions wait for the owner in every mode, including YOLO. One approval covers this call only.', true );
	}
	// YOLO group switch: an email action whose extra switch is on still waits
	// when other plugins' actions are switched off.
	if ( 'yolo' === $mode && 'read' !== $category && class_exists( 'BT_MCP_Yolo_Switches' ) && ! BT_MCP_Yolo_Switches::is_on( 'bridge' ) ) {
		return $out( 'park', 'Y1', BT_MCP_Yolo_Switches::hold_reason( 'bridge' ) );
	}
	if ( 'email' === $category && $email_switch_on ) {
		return $out( 'run', bt_mcp_ability_risk_rule( $risk ), 'The customer email switch is on, so email actions run.' );
	}
	$action = bt_mcp_ability_default_action( $category, $risk, $mode );
	$rule   = bt_mcp_ability_risk_rule( $risk );
	if ( 'run' === $action ) {
		return $out( 'run', $rule, 'Runs in ' . $mode . ' mode without approval.' );
	}
	if ( 'additive' === $risk ) {
		$what = 'declares itself non-destructive; ' . $mode . ' mode still asks first';
		if ( 'settings' === $category || 'code' === $category ) {
			$what = 'is a ' . $category . ' action; ' . $mode . ' mode asks first';
		}
	} elseif ( 'destructive' === $risk ) {
		$what = 'declares itself destructive';
	} else {
		$what = 'has no usable risk annotations, so it is treated as destructive';
	}
	$reason = 'Ability ' . $name . ' ' . $what . '.';
	if ( 'destructive' === $risk || 'unknown' === $risk ) {
		$reason .= ' ' . bt_mcp_abilities_snapshot_hint();
	}
	return $out( 'park', $rule, $reason, false );
}

/**
 * Block refusal for a call whose ability the owner blocked, or null.
 *
 * @param array $args Tool arguments (ability name).
 * @return WP_Error|null
 */
function bt_mcp_abilities_blocked_error( $args ) {
	$args = is_array( $args ) ? $args : array();
	if ( is_wp_error( bt_mcp_abilities_guard() ) ) {
		return null;
	}
	$ability = bt_mcp_abilities_lookup( isset( $args['ability'] ) ? $args['ability'] : null );
	if ( is_wp_error( $ability ) ) {
		return null;
	}
	if ( ! bt_mcp_ability_policy_is_blocked( $ability ) ) {
		return null;
	}
	return new WP_Error( 'bt_mcp_owner_blocked', 'This action is blocked by the owner. Do not retry. Nothing was run.', array( 'status' => 403, 'executed' => false ) );
}

/**
 * Block verdict for classify(), or null.
 *
 * @param array $args Tool arguments.
 * @return array|null
 */
function bt_mcp_abilities_blocked_verdict( $args ) {
	$error = bt_mcp_abilities_blocked_error( $args );
	if ( is_wp_error( $error ) ) {
		return array( 'verdict' => 'block', 'rule' => 'OB', 'reason' => 'blocked by the owner' );
	}
	return null;
}

/**
 * Installed plugin folder slug => human-readable plugin Name header.
 *
 * @return array<string,string>
 */
function bt_mcp_ability_plugin_names() {
	if ( ! function_exists( 'get_plugins' ) && defined( 'ABSPATH' ) && file_exists( ABSPATH . 'wp-admin/includes/plugin.php' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
	$all = function_exists( 'get_plugins' ) ? (array) get_plugins() : array();
	$map = array();
	foreach ( $all as $file => $data ) {
		$slug = (string) strtok( (string) $file, '/' );
		if ( '' !== $slug && ! empty( $data['Name'] ) ) {
			$map[ $slug ] = (string) $data['Name'];
		}
	}
	return $map;
}

/**
 * Fallback display name when an ability has no installed plugin header.
 *
 * @param string $slug Slug or namespace.
 * @return string
 */
function bt_mcp_ability_fallback_name( $slug ) {
	if ( 'core' === $slug ) {
		return __( 'WordPress', 'bt-mcp' );
	}
	return ucwords( str_replace( array( '-', '_' ), ' ', (string) $slug ) );
}

/**
 * All visible abilities with their category, default and owner choice,
 * for the settings screen.
 *
 * @return array name => row.
 */
function bt_mcp_ability_policy_catalog( $stored = null ) {
	if ( ! function_exists( 'bt_mcp_abilities_exclusion' ) ) {
		$file = BT_MCP_DIR . 'includes/tools/class-bt-mcp-handlers-abilities.php';
		if ( file_exists( $file ) ) {
			require_once $file;
		}
	}
	if ( ! function_exists( 'wp_get_abilities' ) ) {
		return array();
	}
	$mode      = BT_MCP_Capabilities::mode();
	$stored    = is_array( $stored ) ? $stored : bt_mcp_ability_policy_stored();
	$names_map = bt_mcp_ability_plugin_names();
	$ns_slugs  = array();
	$out       = array();
	foreach ( wp_get_abilities() as $ability ) {
		if ( ! $ability instanceof WP_Ability || '' !== bt_mcp_abilities_exclusion( $ability ) ) {
			continue;
		}
		$name  = (string) $ability->get_name();
		$ns    = (string) strtok( $name, '/' );
		$owner = class_exists( 'BT_MCP_Ability_Owner' ) ? BT_MCP_Ability_Owner::owner( $name ) : null;
		$slug  = is_array( $owner ) && ! empty( $owner['slug'] ) ? (string) $owner['slug'] : '';
		if ( '' !== $slug && '' !== $ns && ! isset( $ns_slugs[ $ns ] ) ) {
			$ns_slugs[ $ns ] = $slug;
		}
		$class = bt_mcp_abilities_classified( $ability );
		$cat   = bt_mcp_ability_policy_category( $ability, array() );
		$pol   = bt_mcp_ability_policy_choice( $ability, $stored );
		$out[ $name ] = array(
			'name'           => $name,
			'namespace'      => $ns,
			'plugin_slug'    => $slug,
			'plugin_name'    => '',
			'label'          => (string) $ability->get_label(),
			'description'    => (string) $ability->get_description(),
			'risk'           => $class['risk'],
			'category'       => $cat,
			'stored_choice'  => $pol['stored'],
			'choice'         => $pol['choice'],
			'changed'        => $pol['changed'],
			'default_action' => bt_mcp_ability_default_action( $cat, $class['risk'], $mode ),
			'fingerprint'    => bt_mcp_ability_fingerprint( $ability ),
		);
	}
	foreach ( $out as $name => $row ) {
		$slug = '' !== $row['plugin_slug'] ? $row['plugin_slug'] : ( isset( $ns_slugs[ $row['namespace'] ] ) ? $ns_slugs[ $row['namespace'] ] : $row['namespace'] );
		$out[ $name ]['plugin_slug'] = $slug;
		$out[ $name ]['plugin_name'] = isset( $names_map[ $slug ] ) ? $names_map[ $slug ] : bt_mcp_ability_fallback_name( $slug );
	}
	ksort( $out );
	return $out;
}

/**
 * Fingerprint of the stored policy plus every visible ability's current
 * category data. A settings form carries it and a save from an older form
 * is refused, so a stale tab cannot overwrite a newer choice or renew a
 * Run fingerprint for a schema the owner never saw.
 *
 * @return string sha256.
 */
function bt_mcp_ability_policy_state( $catalog = null, $stored = null ) {
	$stored  = is_array( $stored ) ? $stored : bt_mcp_ability_policy_stored();
	$catalog = is_array( $catalog ) ? $catalog : bt_mcp_ability_policy_catalog( $stored );
	return hash(
		'sha256',
		(string) wp_json_encode(
			array(
				'stored'  => $stored,
				'catalog' => $catalog,
			)
		)
	);
}

/**
 * Whether an ability call's input names one of Second Shift's own settings.
 *
 * @param array $args Call arguments.
 * @return bool
 */
function bt_mcp_ability_input_touches_own_settings( $args ) {
	$scan = function ( $value ) use ( &$scan ) {
		if ( is_object( $value ) ) {
			$value = get_object_vars( $value );
		}
		if ( is_string( $value ) ) {
			return (bool) preg_match( '/bt_mcp_[a-z0-9_]+/i', $value ) || false !== stripos( $value, 'BT_MCP_MODE' );
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $item ) {
				if ( is_string( $key ) && preg_match( '/bt_mcp_/i', $key ) ) {
					return true;
				}
				if ( $scan( $item ) ) {
					return true;
				}
			}
		}
		return false;
	};
	return $scan( isset( $args['input'] ) ? $args['input'] : null );
}

/**
 * Validate and save owner choices.
 *
 * Rows the form shows unchanged (posted choice equals the shown effective
 * choice) are skipped unless a set-all button forced them, so a stale tab
 * cannot overwrite a newer choice or renew a Run fingerprint. The one case
 * where an unchanged Ask is stored is a Run that already fell back to Ask
 * after a plugin change, so saving accepts that fallback.
 *
 * @param array $choices     ability name => run, ask, block or '' (default).
 * @param array $confirms    ability name => true when the confirm box is ticked.
 * @param array $shown       ability name => effective choice when the form loaded.
 * @param array $was_changed ability name => true when the form showed the changed note.
 * @param array  $forced      ability name => true when a set-all button chose it.
 * @param string $state       policy state the form loaded with ('' skips the check for direct callers).
 * @return true|WP_Error
 */
function bt_mcp_ability_policy_apply( $choices, $confirms = array(), $shown = array(), $was_changed = array(), $forced = array(), $state = '', $lock_owned = false ) {
	$choices     = is_array( $choices ) ? $choices : array();
	$confirms    = is_array( $confirms ) ? $confirms : array();
	$shown       = is_array( $shown ) ? $shown : array();
	$was_changed = is_array( $was_changed ) ? $was_changed : array();
	$forced      = is_array( $forced ) ? $forced : array();
	$owned = is_string( $lock_owned ) && '' !== $lock_owned ? $lock_owned : '';
	if ( '' === $owned ) {
		$lock = bt_mcp_ability_policy_lock_acquire();
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		$owned = $lock;
	}
	try {
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( BT_MCP_ABILITY_POLICY_OPTION, 'options' );
		}
		if ( '' !== $state && ( ! is_string( $state ) || ! hash_equals( $state, bt_mcp_ability_policy_state() ) ) ) {
			BT_MCP_Audit::log( 'bt-mcp/admin-ability-policy', array(), 'denied', 'bt_mcp_policy_stale' );
			return new WP_Error( 'bt_mcp_policy_stale', 'This page is out of date. Reload it and save again.' );
		}
		$next = bt_mcp_ability_policy_rows( $choices, $confirms, $shown, $was_changed, $forced );
		if ( is_wp_error( $next ) ) {
			return $next;
		}
		if ( ! bt_mcp_ability_policy_lock_owned( $owned ) ) {
			BT_MCP_Audit::log( 'bt-mcp/admin-ability-policy', array(), 'denied', 'bt_mcp_policy_busy' );
			return new WP_Error( 'bt_mcp_policy_busy', 'The save lock expired before the write. Reload the page and save again.' );
		}
		$encoded = (string) wp_json_encode( $next );
		update_option( BT_MCP_ABILITY_POLICY_OPTION, $next, false );
		$ok = hash_equals( hash( 'sha256', $encoded ), hash( 'sha256', (string) wp_json_encode( get_option( BT_MCP_ABILITY_POLICY_OPTION, null ) ) ) );
		$names = array_keys( $next );
		BT_MCP_Audit::log(
			'bt-mcp/admin-ability-policy',
			array( 'abilities' => $names ),
			$ok ? 'ok' : 'error',
			'saved ' . count( $next ) . ' owner choice(s)' . ( $ok ? '' : ' read-back mismatch' )
		);
		return $ok ? true : new WP_Error( 'bt_mcp_write_mismatch', 'The action policy did not read back as written.' );
	} finally {
		bt_mcp_ability_policy_lock_release( $owned );
	}
}

/**
 * Build the next stored policy from posted choices, refusing a bad choice,
 * unknown ability or missing money/email confirm before anything is written.
 *
 * @param array $choices     Posted choices.
 * @param array $confirms    Posted confirm boxes.
 * @param array $shown       Choices the form displayed.
 * @param array $was_changed Rows showing the changed note.
 * @param array $forced      Rows a set-all button chose.
 * @return array|WP_Error
 */
function bt_mcp_ability_policy_rows( $choices, $confirms, $shown, $was_changed, $forced ) {
	$catalog = bt_mcp_ability_policy_catalog();
	$next    = bt_mcp_ability_policy_stored();
	foreach ( $choices as $name => $choice ) {
		$name   = (string) $name;
		$choice = is_string( $choice ) ? strtolower( trim( $choice ) ) : '';
		if ( '' !== $choice && ! in_array( $choice, array( 'run', 'ask', 'block' ), true ) ) {
			BT_MCP_Audit::log( 'bt-mcp/admin-ability-policy', array( 'ability' => $name ), 'denied', 'bt_mcp_bad_policy_choice' );
			return new WP_Error( 'bt_mcp_bad_policy_choice', 'Choice must be Run, Ask, Block or Default.' );
		}
		if ( ! isset( $catalog[ $name ] ) ) {
			if ( '' === $choice ) {
				continue;
			}
			BT_MCP_Audit::log( 'bt-mcp/admin-ability-policy', array( 'ability' => $name ), 'denied', 'bt_mcp_unknown_ability' );
			return new WP_Error( 'bt_mcp_unknown_ability', 'That action is not available through the bridge.' );
		}
		if ( isset( $shown[ $name ] ) && ! isset( $forced[ $name ] ) ) {
			$shown_choice = is_string( $shown[ $name ] ) ? strtolower( trim( $shown[ $name ] ) ) : '';
			$accept_ask   = ( 'ask' === $choice && $choice === $shown_choice && ! empty( $was_changed[ $name ] ) );
			if ( $choice === $shown_choice && ! $accept_ask ) {
				continue;
			}
		}
		$row = $catalog[ $name ];
		if ( '' === $choice ) {
			unset( $next[ $name ] );
			continue;
		}
		if ( 'run' === $choice && in_array( $row['category'], array( 'money', 'email' ), true ) && empty( $confirms[ $name ] ) ) {
			BT_MCP_Audit::log( 'bt-mcp/admin-ability-policy', array( 'ability' => $name ), 'denied', 'bt_mcp_policy_confirm' );
			return new WP_Error( 'bt_mcp_policy_confirm', 'Money and email actions need the confirm box before they can be set to Run.' );
		}
		$ability = bt_mcp_abilities_lookup( $name );
		if ( is_wp_error( $ability ) ) {
			BT_MCP_Audit::log( 'bt-mcp/admin-ability-policy', array( 'ability' => $name ), 'denied', 'bt_mcp_unknown_ability' );
			return new WP_Error( 'bt_mcp_unknown_ability', 'That action is not available through the bridge.' );
		}
		$next[ $name ] = array(
			'choice'      => $choice,
			'fingerprint' => bt_mcp_ability_fingerprint( $ability ),
			'set_by'      => (int) get_current_user_id(),
			'set_at'      => time(),
		);
	}
	return $next;
}

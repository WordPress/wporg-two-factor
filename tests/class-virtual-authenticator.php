<?php
/**
 * A software passkey for tests.
 *
 * @package WordPressdotorg\Two_Factor
 */

use WildWolf\WordPress\TwoFactorWebAuthn\WebAuthn_User;
use WildWolf\WordPress\TwoFactorWebAuthn\Vendor\MadWizard\WebAuthn\{
	Crypto\CoseAlgorithm,
	Crypto\Ec2Key,
	Format\ByteBuffer,
};

defined( 'WPINC' ) || die();

/**
 * Registers a key for a user and answers challenges with it, as a browser and its authenticator would.
 */
class Virtual_Authenticator {
	/**
	 * The private key.
	 *
	 * @var OpenSSLAsymmetricKey
	 */
	private $private_key;

	/**
	 * The ID of the credential, base64url-encoded.
	 *
	 * @var string
	 */
	public $credential_id;

	/**
	 * The handle of the user the credential belongs to, base64url-encoded.
	 *
	 * @var string
	 */
	public $user_handle = '';

	/**
	 * The signature counter.
	 *
	 * @var int
	 */
	public $counter = 0;

	/**
	 * Creates a key pair.
	 */
	public function __construct() {
		$this->credential_id = self::base64url_encode( random_bytes( 32 ) );
		$this->private_key   = openssl_pkey_new(
			array(
				'private_key_type' => OPENSSL_KEYTYPE_EC,
				'curve_name'       => 'prime256v1',
			)
		);
	}

	/**
	 * Registers a new key for a user, as the settings screen does.
	 *
	 * @param WP_User $user The user.
	 * @return self
	 */
	public static function register( WP_User $user ): self {
		global $wpdb;

		$authenticator = new self();
		$details       = openssl_pkey_get_details( $authenticator->private_key );
		$public_key    = new Ec2Key(
			new ByteBuffer( str_pad( $details['ec']['x'], 32, "\0", STR_PAD_LEFT ) ),
			new ByteBuffer( str_pad( $details['ec']['y'], 32, "\0", STR_PAD_LEFT ) ),
			Ec2Key::CURVE_P256,
			CoseAlgorithm::ES256
		);

		$authenticator->user_handle = WebAuthn_User::get_for( $user )->getUserHandle()->toString();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- The WebAuthn plugin's own table.
		$wpdb->insert(
			$wpdb->webauthn_credentials,
			array(
				'user_handle'   => $authenticator->user_handle,
				'credential_id' => $authenticator->credential_id,
				'public_key'    => $public_key->toString(),
				'counter'       => 0,
				'name'          => 'Test key',
				'added'         => time(),
				'last_used'     => 0,
				'u2f'           => 0,
			)
		);

		// The WordPress.org provider caches whether a user has keys.
		wp_cache_delete( 'webauthn:' . $user->ID, 'users' );

		return $authenticator;
	}

	/**
	 * Answers a challenge.
	 *
	 * @param string $challenge The challenge, base64url-encoded.
	 * @param array  $args      {
	 *     What the response says. All optional.
	 *
	 *     @type string $origin        The origin of the page that asked. Default the test site's.
	 *     @type string $rp_id         The relying party ID. Default the test site's.
	 *     @type bool   $user_verified Whether the key verified its user. Default true.
	 *     @type bool   $user_handle   Whether the response names the user, as passkeys do. Default true.
	 *     @type int    $counter       The signature counter. Default one more than the last.
	 *     @type string $signed_data   What the key signs instead of the response, to forge a signature.
	 * }
	 * @return string The response as the login script posts it.
	 */
	public function get_assertion( string $challenge, array $args = array() ): string {
		$args = wp_parse_args(
			$args,
			array(
				'origin'        => 'https://' . WP_TESTS_DOMAIN,
				'rp_id'         => WP_TESTS_DOMAIN,
				'user_verified' => true,
				'user_handle'   => true,
				'counter'       => $this->counter + 1,
				'signed_data'   => null,
			)
		);

		$this->counter = $args['counter'];

		$client_data = wp_json_encode(
			array(
				'type'        => 'webauthn.get',
				'challenge'   => $challenge,
				'origin'      => $args['origin'],
				'crossOrigin' => false,
			),
			JSON_UNESCAPED_SLASHES
		);

		// The user is present (0x01), and verified (0x04) or not.
		$flags              = 0x01 | ( $args['user_verified'] ? 0x04 : 0 );
		$authenticator_data = hash( 'sha256', $args['rp_id'], true ) . chr( $flags ) . pack( 'N', $args['counter'] );

		openssl_sign(
			$args['signed_data'] ?? $authenticator_data . hash( 'sha256', $client_data, true ),
			$signature,
			$this->private_key,
			OPENSSL_ALGO_SHA256
		);

		return wp_json_encode(
			array(
				'id'                     => $this->credential_id,
				'type'                   => 'public-key',
				'clientExtensionResults' => new stdClass(),
				'response'               => array(
					'clientDataJSON'    => self::base64url_encode( $client_data ),
					'authenticatorData' => self::base64url_encode( $authenticator_data ),
					'signature'         => self::base64url_encode( $signature ),
					'userHandle'        => $args['user_handle'] ? $this->user_handle : null,
				),
			)
		);
	}

	/**
	 * Encodes bytes the way WebAuthn does.
	 *
	 * @param string $bytes The bytes.
	 * @return string
	 */
	public static function base64url_encode( string $bytes ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- WebAuthn's encoding.
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
	}
}

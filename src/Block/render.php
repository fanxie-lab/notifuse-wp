<?php
/**
 * Server render for the Notifuse signup block.
 *
 * Markup is deliberately plain — a form, real labels, a native email input
 * and a button — because that is exactly what themes such as Blocksy
 * already style. Inheritance is achieved by not overriding.
 *
 * @var array    $attributes
 * @var string   $content
 * @var WP_Block $block
 *
 * @package Notifuse\WP
 */

declare( strict_types=1 );

use Notifuse\WP\Security\Honeypot;

$notifuse_connection = (string) ( $attributes['connectionId'] ?? '' );
$notifuse_list       = (string) ( $attributes['listId'] ?? '' );

// An unconfigured block renders nothing rather than a broken form.
if ( '' === $notifuse_connection || '' === $notifuse_list ) {
	return '';
}

$notifuse_instance = wp_unique_id( 'notifuse-signup-' );
$notifuse_style    = 'baseline' === ( $attributes['styleMode'] ?? 'inherit' ) ? ' is-style-baseline' : '';

/**
 * Render one labelled text field.
 */
$notifuse_field = static function ( string $name, string $type, string $label, string $placeholder, string $id, bool $required, string $autocomplete ): void {
	?>
	<div class="wp-block-notifuse-signup__field">
		<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label>
		<input
			type="<?php echo esc_attr( $type ); ?>"
			id="<?php echo esc_attr( $id ); ?>"
			name="<?php echo esc_attr( $name ); ?>"
			placeholder="<?php echo esc_attr( $placeholder ); ?>"
			autocomplete="<?php echo esc_attr( $autocomplete ); ?>"
			<?php echo $required ? 'required' : ''; ?>
		/>
	</div>
	<?php
};
?>
<div <?php
// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- get_block_wrapper_attributes() esc_attr()s every value it emits.
echo get_block_wrapper_attributes(
	array(
		'class'           => 'wp-block-notifuse-signup' . $notifuse_style,
		'data-connection' => $notifuse_connection,
		'data-list'       => $notifuse_list,
		'data-post'       => (string) get_the_ID(),
		'data-endpoint'   => esc_url_raw( rest_url( 'notifuse/v1/subscribe' ) ),
	)
);
?>>
	<form class="wp-block-notifuse-signup__form" method="post" novalidate>
		<?php
		if ( ! empty( $attributes['showFirstName'] ) ) {
			$notifuse_field(
				'first_name',
				'text',
				(string) ( $attributes['firstNameLabel'] ?? '' ),
				'',
				$notifuse_instance . '-first',
				false,
				'given-name'
			);
		}

		if ( ! empty( $attributes['showLastName'] ) ) {
			$notifuse_field(
				'last_name',
				'text',
				(string) ( $attributes['lastNameLabel'] ?? '' ),
				'',
				$notifuse_instance . '-last',
				false,
				'family-name'
			);
		}

		$notifuse_field(
			'email',
			'email',
			(string) ( $attributes['emailLabel'] ?? '' ),
			(string) ( $attributes['emailPlaceholder'] ?? '' ),
			$notifuse_instance . '-email',
			true,
			'email'
		);
		?>

		<div class="wp-block-notifuse-signup__honeypot" aria-hidden="true">
			<label for="<?php echo esc_attr( $notifuse_instance . '-hp' ); ?>">
				<?php esc_html_e( 'Leave this field empty', 'notifuse-wp' ); ?>
			</label>
			<input
				type="text"
				id="<?php echo esc_attr( $notifuse_instance . '-hp' ); ?>"
				name="<?php echo esc_attr( Honeypot::FIELD ); ?>"
				tabindex="-1"
				autocomplete="off"
			/>
		</div>

		<input
			type="hidden"
			name="<?php echo esc_attr( Honeypot::TIMESTAMP_FIELD ); ?>"
			value="<?php echo esc_attr( (string) time() ); ?>"
		/>

		<div class="wp-block-notifuse-signup__submit">
			<button type="submit"><?php echo esc_html( (string) ( $attributes['submitLabel'] ?? '' ) ); ?></button>
		</div>
	</form>

	<div
		class="wp-block-notifuse-signup__message"
		role="status"
		aria-live="polite"
		hidden
	></div>

	<script type="application/json" class="wp-block-notifuse-signup__messages">
		<?php
		echo wp_json_encode(
			array(
				'pending' => wp_kses_post( (string) ( $attributes['messagePending'] ?? '' ) ),
				'active'  => wp_kses_post( (string) ( $attributes['messageActive'] ?? '' ) ),
				'already' => wp_kses_post( (string) ( $attributes['messageAlready'] ?? '' ) ),
				'error'   => wp_kses_post( (string) ( $attributes['messageError'] ?? '' ) ),
			)
		);
		?>
	</script>
</div>

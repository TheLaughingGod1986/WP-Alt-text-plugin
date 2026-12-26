<?php
/**
 * A single, administrator-requested reminder for the site's shared wallet.
 * WordPress owns the schedule. Neither plugin stores an email address.
 */

namespace BeepBeepAI\AltTextGenerator;

defined( 'ABSPATH' ) || exit;

final class Credit_Reminder {
    private const HOOK = 'bbai_credit_reminder';
    private const OTHER_HOOK = 'beepti_credit_reminder';

    public static function init(): void {
        add_action( 'admin_post_' . self::HOOK, [ self::class, 'change' ] );
        add_action( self::HOOK, [ self::class, 'deliver' ], 10, 2 );
    }

    public static function deactivate(): void {
        wp_unschedule_hook( self::HOOK );
    }

    // A change of site, administrator address or salts invalidates old requests.
    private static function args( \WP_User $user ): array {
        return [ (int) $user->ID, wp_hash( home_url() . '|' . $user->user_email ) ];
    }

    public static function controls(): ?array {
        if ( ! current_user_can( 'manage_options' ) ) {
            return null;
        }
        $args = self::args( wp_get_current_user() );
        $pending = wp_next_scheduled( self::HOOK, $args ) ?: wp_next_scheduled( self::OTHER_HOOK, $args );
        return [
            'url'     => admin_url( 'admin-post.php' ),
            'action'  => self::HOOK,
            'nonce'   => wp_create_nonce( self::HOOK ),
            'pending' => $pending ?: 0,
        ];
    }

    public static function change(): void {
        $method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
        if ( 'POST' !== $method || ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'Administrator access required.', 'beepbeep-ai-alt-text-generator' ), '', [ 'response' => 403 ] );
        }
        check_admin_referer( self::HOOK );
        $args = self::args( wp_get_current_user() );
        $choice = isset( $_POST['choice'] ) && is_string( $_POST['choice'] ) ? sanitize_key( wp_unslash( $_POST['choice'] ) ) : '';
        $ok = false;
        if ( 'cancel' === $choice ) {
            $own = wp_clear_scheduled_hook( self::HOOK, $args );
            $other = wp_clear_scheduled_hook( self::OTHER_HOOK, $args );
            $ok = false !== $own && false !== $other;
        } elseif ( 'schedule' === $choice ) {
            $shown = isset( $_POST['reset'] ) && is_string( $_POST['reset'] ) ? absint( wp_unslash( $_POST['reset'] ) ) : 0;
            $reset = self::confirmed_reset();
            if ( $reset > time() && $shown === $reset && is_email( wp_get_current_user()->user_email ) ) {
                $existing = wp_next_scheduled( self::HOOK, $args ) ?: wp_next_scheduled( self::OTHER_HOOK, $args );
                $ok = $existing ? $existing === $reset : wp_schedule_single_event( $reset, self::HOOK, $args );
            }
        }
        if ( ! $ok ) {
            wp_die( esc_html__( 'Could not update the reminder. Reload the dashboard and try again.', 'beepbeep-ai-alt-text-generator' ), '', [ 'back_link' => true ] );
        }
        wp_safe_redirect( admin_url( 'admin.php?page=bbai' ) );
        exit;
    }

    private static function confirmed_reset(): int {
        require_once __DIR__ . '/class-credit-reset.php';
        $client = API_Client_V2::get_instance();
        if ( ! $client->is_authenticated() ) {
            return 0;
        }
        $usage = $client->get_usage();
        $reset = is_array( $usage ) ? Credit_Reset::from_usage( $usage, time() ) : null;
        return $reset['timestamp'] ?? 0;
    }

    public static function deliver( int $id, string $fingerprint ): void {
        $user = get_userdata( $id );
        if ( ! $user || ! user_can( $user, 'manage_options' ) || ! is_email( $user->user_email )
            || ! hash_equals( self::args( $user )[1], $fingerprint ) || ! API_Client_V2::get_instance()->is_authenticated() ) {
            return;
        }
        wp_mail(
            $user->user_email,
            __( 'Your OpptiAI credit reminder', 'beepbeep-ai-alt-text-generator' ),
            __( 'You asked for a one-time reminder to check your monthly credits. Open your WordPress dashboard to see the current balance.', 'beepbeep-ai-alt-text-generator' )
                . "\n\n" . admin_url( 'admin.php?page=bbai' )
        );
    }
}

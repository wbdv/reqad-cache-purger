<?php
/**
 * Database cleanup: delete what WordPress keeps but no page shows.
 *
 * Each kind has its own count and button on the settings page. Items go
 * through WordPress's own delete functions, so their meta, terms and
 * comments go with them and other plugins hear about it. A run stops after
 * about 20 seconds and the page asks for the rest, so a site with tens of
 * thousands of revisions does not time out.
 *
 * None of these items is shown to visitors, so the cache is not purged for
 * them: the purge hooks are taken off while the cleanup runs.
 *
 * @package Nginx_Cache_Purger
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * The kinds of cleanup, in the order shown.
 *
 * @return array<string, array{label: string, help: string}>
 */
function ngxcp_db_kinds() {
    return array(
        'revisions'       => array(
            'label' => __( 'Post revisions', 'reqad-cache-purger' ),
            'help'  => __( 'Older versions saved each time a post or page is updated.', 'reqad-cache-purger' ),
        ),
        'auto_drafts'     => array(
            'label' => __( 'Auto-drafts', 'reqad-cache-purger' ),
            'help'  => __( 'Empty drafts WordPress makes when the editor is opened. Those of the last day are kept.', 'reqad-cache-purger' ),
        ),
        'trash_posts'     => array(
            'label' => __( 'Trashed posts', 'reqad-cache-purger' ),
            'help'  => __( 'Posts, pages and products in the trash. They cannot be restored afterwards.', 'reqad-cache-purger' ),
        ),
        'spam_comments'   => array(
            'label' => __( 'Spam comments', 'reqad-cache-purger' ),
            'help'  => '',
        ),
        'trash_comments'  => array(
            'label' => __( 'Trashed comments', 'reqad-cache-purger' ),
            'help'  => '',
        ),
        'transients'      => array(
            'label' => __( 'Expired transients', 'reqad-cache-purger' ),
            'help'  => __( 'Temporary data plugins stored and no longer use.', 'reqad-cache-purger' ),
        ),
    );
}

/**
 * A day ago in the site's time: auto-drafts have no GMT date (WordPress's own
 * cleanup of them goes by post_date too).
 *
 * @return string
 */
function ngxcp_db_day_ago() {
    return wp_date( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
}

/**
 * Ids of the items of one kind (posts or comments), at most $limit.
 *
 * @param string $kind
 * @param int    $limit
 * @return int[]
 */
function ngxcp_db_ids( $kind, $limit ) {
    global $wpdb;
    // Core tables, values prepared; a cleanup list is not object-cache material.
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    switch ( $kind ) {
        case 'revisions':
            return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'revision' LIMIT %d", $limit ) ) );
        case 'auto_drafts':
            return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'auto-draft' AND post_date < %s LIMIT %d", ngxcp_db_day_ago(), $limit ) ) );
        case 'trash_posts':
            return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'trash' LIMIT %d", $limit ) ) );
        case 'spam_comments':
            return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT comment_ID FROM {$wpdb->comments} WHERE comment_approved = 'spam' LIMIT %d", $limit ) ) );
        case 'trash_comments':
            return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT comment_ID FROM {$wpdb->comments} WHERE comment_approved = 'trash' LIMIT %d", $limit ) ) );
    }
    // phpcs:enable
    return array();
}

/**
 * How many items of one kind there are.
 *
 * @param string $kind
 * @return int
 */
function ngxcp_db_count( $kind ) {
    global $wpdb;
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    switch ( $kind ) {
        case 'revisions':
            return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'revision'" );
        case 'auto_drafts':
            return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'auto-draft' AND post_date < %s", ngxcp_db_day_ago() ) );
        case 'trash_posts':
            return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'trash'" );
        case 'spam_comments':
            return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_approved = 'spam'" );
        case 'trash_comments':
            return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_approved = 'trash'" );
        case 'transients':
            $like = $wpdb->esc_like( '_transient_timeout_' ) . '%';
            $n    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value < %d", $like, time() ) );
            if ( ! is_multisite() ) {
                $like = $wpdb->esc_like( '_site_transient_timeout_' ) . '%';
                $n   += (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value < %d", $like, time() ) );
            }
            return $n;
    }
    // phpcs:enable
    return 0;
}

/**
 * Delete items of one kind for up to $seconds.
 *
 * @param string $kind
 * @param int    $seconds
 * @return int Items deleted.
 */
function ngxcp_db_clean( $kind, $seconds = 20 ) {
    if ( 'transients' === $kind ) {
        $before = ngxcp_db_count( 'transients' );
        delete_expired_transients( true );
        return max( 0, $before - ngxcp_db_count( 'transients' ) );
    }

    ngxcp_db_unhook_purges();
    $start = microtime( true );
    $done  = 0;
    while ( microtime( true ) - $start < $seconds ) {
        $ids = ngxcp_db_ids( $kind, 100 );
        if ( ! $ids ) {
            break;
        }
        $before = $done;
        foreach ( $ids as $id ) {
            switch ( $kind ) {
                case 'revisions':
                    $ok = wp_delete_post_revision( $id );
                    break;
                case 'auto_drafts':
                case 'trash_posts':
                    $ok = wp_delete_post( $id, true );
                    break;
                default:
                    $ok = wp_delete_comment( $id, true );
            }
            if ( $ok && ! is_wp_error( $ok ) ) {
                $done++;
            }
            if ( microtime( true ) - $start >= $seconds ) {
                break;
            }
        }
        // Nothing could be deleted (a plugin refused): stop instead of looping.
        if ( $done === $before ) {
            break;
        }
    }
    return $done;
}

/**
 * The cleanup deletes only what visitors never see: no purges meanwhile.
 */
function ngxcp_db_unhook_purges() {
    remove_action( 'before_delete_post', 'ngxcp_purge_on_delete_post' );
    remove_action( 'transition_post_status', 'ngxcp_purge_on_transition_post_status', 10 );
    remove_action( 'set_object_terms', 'ngxcp_purge_on_set_object_terms', 10 );
    remove_action( 'transition_comment_status', 'ngxcp_purge_on_comment_status', 10 );
    remove_action( 'edit_comment', 'ngxcp_purge_on_edit_comment' );
}

/**
 * AJAX: clean one kind. Answers with what was deleted and what is left.
 */
function ngxcp_ajax_db_clean() {
    check_ajax_referer( 'ngxcp_db_clean', 'nonce' );
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( array( 'message' => __( 'Permission denied.', 'reqad-cache-purger' ) ) );
    }
    $kind = isset( $_POST['kind'] ) ? sanitize_key( wp_unslash( $_POST['kind'] ) ) : '';
    if ( ! isset( ngxcp_db_kinds()[ $kind ] ) ) {
        wp_send_json_error( array( 'message' => __( 'Unknown cleanup.', 'reqad-cache-purger' ) ) );
    }
    $deleted = ngxcp_db_clean( $kind );
    ngxcp_log( 'Database cleanup: ' . $deleted . ' ' . $kind . ' deleted.' );
    wp_send_json_success(
        array(
            'deleted' => $deleted,
            'left'    => ngxcp_db_count( $kind ),
        )
    );
}
add_action( 'wp_ajax_ngxcp_db_clean', 'ngxcp_ajax_db_clean' );

/**
 * The cleanup box on the settings page: tick the kinds, press Delete
 * selected, and each row is marked as its turn comes and ends.
 */
function ngxcp_db_render() {
    ?>
    <div class="ngxcp-box" id="ngxcp-db">
        <h2><?php esc_html_e( 'Database cleanup', 'reqad-cache-purger' ); ?></h2>
        <p><?php esc_html_e( 'Deletes what WordPress keeps but no visitor sees. It cannot be undone: have a recent backup.', 'reqad-cache-purger' ); ?></p>
        <form id="ngxcp-db-form">
            <table class="form-table" role="presentation">
                <?php foreach ( ngxcp_db_kinds() as $kind => $info ) : ?>
                    <?php $count = ngxcp_db_count( $kind ); ?>
                    <tr class="ngxcp-db-item" data-kind="<?php echo esc_attr( $kind ); ?>">
                        <th scope="row">
                            <label>
                                <input type="checkbox" class="ngxcp-db-check" value="<?php echo esc_attr( $kind ); ?>" <?php disabled( 0, $count ); ?> />
                                <span class="ngxcp-db-label"><?php echo esc_html( $info['label'] ); ?></span>
                            </label>
                        </th>
                        <td>
                            <div class="ngxcp-db-row">
                                <span class="ngxcp-db-count"><?php echo esc_html( number_format_i18n( $count ) ); ?></span>
                                <span class="ngxcp-db-result"></span>
                            </div>
                            <?php if ( '' !== $info['help'] ) : ?>
                                <p class="description"><?php echo esc_html( $info['help'] ); ?></p>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </table>
            <p class="ngxcp-db-submit">
                <button type="submit" class="button button-primary" id="ngxcp-db-submit" disabled><?php esc_html_e( 'Delete selected', 'reqad-cache-purger' ); ?></button>
                <span id="ngxcp-db-summary"></span>
            </p>
        </form>
    </div>
    <?php
}

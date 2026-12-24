<?php
namespace SKELSTEM\Leads;

use SKELSTEM\Core\Permission;

class Lead_View_Page {

    private $hook = '';

    public function register() {
        add_action( 'admin_menu', [ $this, 'add_hidden_page' ] );
        add_action( 'admin_enqueue_scripts', [ $this, 'assets' ] );
    }

    public function add_hidden_page() {
        $this->hook = add_submenu_page( '', __( 'View Lead', 'skelstem' ), __( 'View Lead', 'skelstem' ), 'bos_view_leads', 'skelstem-lead', [ $this, 'render' ] );
        if ( $this->hook ) add_action( 'load-' . $this->hook, [ $this, 'set_screen_title' ] );
    }

    /**
     * Pages registered without a parent menu have no title, which leaves the
     * browser tab blank and makes admin-header.php call strip_tags( null ).
     */
    public function set_screen_title() {
        global $title;
        $lead_id = isset( $_GET['lead_id'] ) ? absint( $_GET['lead_id'] ) : 0;
        $lead    = $lead_id ? get_post( $lead_id ) : null;
        $name    = ( $lead && Permission::can( 'bos_view_leads', $lead ) ) ? trim( wp_strip_all_tags( get_the_title( $lead ) ) ) : '';
        /* translators: %s: lead name */
        $title = $name !== '' ? sprintf( __( 'Lead: %s', 'skelstem' ), $name ) : __( 'View Lead', 'skelstem' );
    }

    public static function url( $lead_id ) {
        return admin_url( 'admin.php?page=skelstem-lead&lead_id=' . absint( $lead_id ) );
    }

    public function assets( $hook ) {
        if ( $hook !== $this->hook ) return;
        $lead_id = isset( $_GET['lead_id'] ) ? absint( $_GET['lead_id'] ) : 0;
        $lead    = $lead_id ? get_post( $lead_id ) : null;
        if ( ! $lead || ! Permission::can( 'bos_edit_leads', $lead ) ) return;

        wp_enqueue_script( 'skelstem-lead-qual', SKELSTEM_PLUGIN_URL . 'assets/js/lead-qualification.js', [], SKELSTEM_VERSION, true );
        wp_localize_script( 'skelstem-lead-qual', 'SKQ', [
            'rest'    => rest_url( SKELSTEM_REST_NS . '/leads/' . $lead_id ),
            'nonce'   => wp_create_nonce( 'wp_rest' ),
            'version' => max( 1, (int) get_post_meta( $lead_id, 'skelstem_lead_version', true ) ),
            'currencySymbol' => preg_replace( '/^[A-Z]{3}\s*/', '', (string) ( Property_Catalog::currencies()[ Property_Catalog::default_currency() ] ?? Property_Catalog::default_currency() ) ) ?: Property_Catalog::default_currency() . ' ',
            'labels'  => Leads_Service::field_labels(),
            'options' => [
                'property_type' => Leads_Service::property_types(),
                'timeline'      => Leads_Service::timelines(),
                'readiness'     => Leads_Service::readiness_levels(),
            ],
        ] );
    }

    /* ---------- helpers ---------- */

    private function form_open( $lead_id, $do, $style = '' ) {
        echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="sk-inline" style="' . esc_attr( $style ) . '">';
        echo '<input type="hidden" name="action" value="skelstem_lead_action">';
        echo '<input type="hidden" name="lead_id" value="' . absint( $lead_id ) . '">';
        echo '<input type="hidden" name="do" value="' . esc_attr( $do ) . '">';
        wp_nonce_field( 'skelstem_lead_action_' . $lead_id );
    }

    private function when( $mysql ) {
        if ( empty( $mysql ) ) return '—';
        $ts  = $this->timestamp( $mysql );
        if ( ! $ts ) return '—';
        $now = current_datetime()->getTimestamp();
        $rel = $ts > $now ? 'in ' . human_time_diff( $now, $ts ) : human_time_diff( $ts, $now ) . ' ago';
        return esc_html( wp_date( 'j M Y, H:i', $ts ) ) . ' <span class="sk-muted">(' . esc_html( $rel ) . ')</span>';
    }

    private function timestamp( $mysql ) {
        $date = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', (string) $mysql, wp_timezone() );
        return $date ? $date->getTimestamp() : 0;
    }

    private function user_name( $id ) {
        $u = $id ? get_userdata( (int) $id ) : null;
        return $u ? $u->display_name : '—';
    }

    private function select( $field, $options, $current, $disabled ) {
        echo '<select data-sk-field="' . esc_attr( $field ) . '" ' . disabled( $disabled, true, false ) . '>';
        echo '<option value="">—</option>';
        foreach ( $options as $k => $label ) {
            echo '<option value="' . esc_attr( $k ) . '" ' . selected( $current, $k, false ) . '>' . esc_html( $label ) . '</option>';
        }
        echo '</select>';
    }

    /* ---------- page ---------- */

    public function render() {
        $lead_id = isset( $_GET['lead_id'] ) ? absint( $_GET['lead_id'] ) : 0;
        $lead    = $lead_id ? get_post( $lead_id ) : null;

        if ( ! $lead || $lead->post_type !== 'skelstem_lead' ) wp_die( esc_html__( 'Lead not found.', 'skelstem' ) );
        if ( ! Permission::can( 'bos_view_leads', $lead ) ) wp_die( esc_html__( 'You do not have permission to view this lead.', 'skelstem' ) );

        $m          = Leads_Meta::get_all( $lead_id );
        $linked_property = $m['property_id'] ? get_post( (int) $m['property_id'] ) : null;
        $status     = $m['status'] ?: 'new';
        $stages     = Leads_Service::stages();
        $created_at = get_post_meta( $lead_id, 'skelstem_lead_created_at', true ) ?: $lead->post_date;
        $now        = current_datetime()->getTimestamp();
        $fu_ts      = $m['next_follow_up'] ? $this->timestamp( $m['next_follow_up'] ) : 0;
        $overdue    = $fu_ts && $fu_ts < $now;
        $closed     = in_array( $status, [ 'won', 'lost' ], true );
        $can_edit   = Permission::can( 'bos_edit_leads', $lead );
        $can_assign = Permission::can( 'bos_assign_leads' );
        $can_won    = Permission::can( 'bos_move_lead_won' );
        $can_lost   = Permission::can( 'bos_move_lead_lost' );
        $can_reopen = ( $status === 'won' && $can_won ) || ( $status === 'lost' && $can_lost );
        $activities = Activities::for_lead( $lead_id );
        $q          = Leads_Service::qualification_values( $lead_id );
        $q_disabled = ! $can_edit;

        $response = $m['first_contact_at'] ? human_time_diff( $this->timestamp( $created_at ), $this->timestamp( $m['first_contact_at'] ) ) : '—';
        $flash    = isset( $_GET['skmsg'] ) ? sanitize_text_field( wp_unslash( $_GET['skmsg'] ) ) : '';
        ?>
        <style>
            .sk-wrap{max-width:1040px}
            .sk-card{background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:18px 20px;margin:16px 0}
            .sk-card h2{margin:0 0 12px;font-size:16px}
            .sk-head{display:flex;align-items:center;gap:12px;flex-wrap:wrap}
            .sk-pill{display:inline-block;padding:3px 11px;border-radius:999px;font-size:11px;font-weight:600;text-transform:uppercase;background:#f0f0f1;color:#1d2327}
            .sk-pill--contacted,.sk-pill--qualified{background:#e7f0ff;color:#1e4f8a}
            .sk-pill--inspection_scheduled,.sk-pill--negotiation{background:#fff4d6;color:#7a5a00}
            .sk-pill--won{background:#dff5e1;color:#1e6e1e}
            .sk-pill--lost{background:#fbe6e6;color:#8a1f1f}
            .sk-muted{color:#646970}
            .sk-meta{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:10px 24px;margin-top:10px}
            .sk-meta div span{display:block;font-size:11px;text-transform:uppercase;color:#646970;letter-spacing:.4px}
            .sk-actions{display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;margin-top:14px;padding-top:14px;border-top:1px solid #f0f0f1}
            .sk-inline{display:flex;gap:6px;align-items:flex-end;flex-wrap:wrap}
            .sk-inline label,.sk-qgrid label{display:flex;flex-direction:column;font-size:12px;color:#50575e;gap:3px}
            .sk-inline input[type=text],.sk-inline input[type=datetime-local],.sk-inline select{min-width:160px}
            .sk-overdue{color:#b32d2e;font-weight:600}
            .sk-timeline{list-style:none;margin:12px 0 0;padding:0}
            .sk-timeline li{padding:10px 0;border-top:1px solid #f0f0f1}
            .sk-timeline li:first-child{border-top:0}
            .sk-tl-type{display:inline-block;min-width:74px;font-size:11px;font-weight:600;text-transform:uppercase;color:#1e4f8a}
            .sk-tl-type--system{color:#646970}
            .sk-done{opacity:.6}
            /* qualification */
            .sk-qhead{display:flex;justify-content:space-between;align-items:center}
            .sk-qgrid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px 20px}
            .sk-qgrid input,.sk-qgrid select,.sk-qgrid textarea{width:100%}
            .sk-qwide{grid-column:1/-1}
            .sk-save{font-size:11px;font-weight:600;padding:3px 10px;border-radius:999px;background:#f0f0f1;color:#50575e}
            .sk-save--ok{background:#dff5e1;color:#1e6e1e}
            .sk-save--saving{background:#e7f0ff;color:#1e4f8a}
            .sk-save--dirty{background:#fff4d6;color:#7a5a00}
            .sk-save--err{background:#fbe6e6;color:#8a1f1f}
            .sk-field-error{border-color:#d63638!important;box-shadow:0 0 0 1px #d63638}
            .sk-errlist{color:#b32d2e;margin:10px 0 0 18px}
            .sk-notice{margin-top:10px;padding:8px 12px;background:#e7f0ff;border-left:4px solid #2271b1;font-size:13px}
            /* conflict modal */
            .sk-modal-overlay{position:fixed;inset:0;background:rgba(0,0,0,.55);z-index:100000;display:flex;align-items:center;justify-content:center}
            .sk-modal{background:#fff;border-radius:10px;padding:24px 28px;max-width:760px;width:92%;max-height:85vh;overflow:auto;box-shadow:0 20px 60px rgba(0,0,0,.3)}
            .sk-modal h2{margin:0 0 8px}
            .sk-diff{width:100%;border-collapse:collapse;margin:14px 0}
            .sk-diff th,.sk-diff td{text-align:left;padding:8px 10px;border-bottom:1px solid #f0f0f1;vertical-align:top}
            .sk-diff .sk-yours{color:#1e4f8a;font-weight:600}
            .sk-diff .sk-server{color:#7a5a00;font-weight:600}
            .sk-modal-actions{display:flex;gap:10px;flex-wrap:wrap;justify-content:flex-end}
        </style>

        <div class="wrap sk-wrap bos-admin-screen bos-lead-page">

            <?php if ( $flash ) :
                $ok = strpos( $flash, 'ok:' ) === 0; ?>
                <div class="notice notice-<?php echo $ok ? 'success' : 'error'; ?> is-dismissible"><p><?php echo esc_html( substr( $flash, strpos( $flash, ':' ) + 1 ) ); ?></p></div>
            <?php endif; ?>

            <p><a href="<?php echo esc_url( admin_url( 'edit.php?post_type=skelstem_lead' ) ); ?>">&larr; All leads</a></p>

            <!-- HEADER -->
            <div class="sk-card bos-lead-hero-card">
                <div class="sk-head">
                    <h1 class="bos-lead-heading"><?php echo esc_html( $lead->post_title ); ?></h1>
                    <span class="sk-pill sk-pill--<?php echo esc_attr( $status ); ?>"><?php echo esc_html( $stages[ $status ] ?? $status ); ?></span>
                    <?php if ( $overdue && ! $closed ) : ?><span class="sk-overdue">Follow-up overdue</span><?php endif; ?>
                    <?php if ( current_user_can( 'manage_options' ) ) : ?>
                        <a class="button button-small" style="margin-left:auto" href="<?php echo esc_url( admin_url( 'post.php?post=' . $lead_id . '&action=edit' ) ); ?>">WP editor (admin)</a>
                    <?php endif; ?>
                    <?php if ( Permission::can( 'bos_manage_deals', $lead ) ) : ?>
                        <a class="button button-small" href="<?php echo esc_url( \SKELSTEM\Deals\Deal_Desk::lead_url( $lead_id ) ); ?>">Record an offer</a>
                    <?php endif; ?>
                </div>

                <div class="sk-meta">
                    <div><span>Phone</span><?php echo $m['phone'] ? '<a href="tel:' . esc_attr( $m['phone'] ) . '">' . esc_html( $m['phone'] ) . '</a>' : '—'; ?></div>
                    <div><span>Email</span><?php echo $m['email'] ? '<a href="mailto:' . esc_attr( $m['email'] ) . '">' . esc_html( $m['email'] ) . '</a>' : '—'; ?></div>
                    <div><span>Property interest</span><?php if ( $linked_property && $linked_property->post_type === Property_Catalog::POST_TYPE ) : ?><?php if ( Property_Catalog::is_public( $linked_property->ID ) ) : ?><a href="<?php echo esc_url( get_permalink( $linked_property->ID ) ); ?>"><?php endif; ?><?php echo esc_html( $linked_property->post_title ); ?><?php if ( ! Property_Catalog::is_public( $linked_property->ID ) ) : ?> (not publicly listed)<?php else : ?></a><?php endif; ?><?php else : ?>—<?php endif; ?></div>
                    <div><span>Owner</span><?php echo esc_html( $this->user_name( $m['owner'] ) ); ?></div>
                    <div><span>Source</span><?php echo esc_html( Leads_Service::source_label( $m['source'] ) ); ?></div>
                    <?php if ( ! empty( $m['campaign_name'] ) ) : ?><div><span>Campaign</span><?php echo esc_html( $m['campaign_name'] ); ?></div><?php endif; ?>
                    <?php if ( ! empty( $m['campaign_id'] ) ) : ?><div><span>Campaign reference</span><?php echo esc_html( $m['campaign_id'] ); ?></div><?php endif; ?>
                    <?php if ( ! empty( $m['ad_id'] ) ) : ?><div><span>Ad reference</span><?php echo esc_html( $m['ad_id'] ); ?></div><?php endif; ?>
                    <?php if ( ! empty( $m['form_id'] ) ) : ?><div><span>Form reference</span><?php echo esc_html( $m['form_id'] ); ?></div><?php endif; ?>
                    <div><span>Referring realtor</span><?php echo esc_html( $m['referral_agent'] ?: '—' ); ?><?php if ( $m['referral_brokerage'] ) : ?><br><span><?php echo esc_html( $m['referral_brokerage'] ); ?></span><?php endif; ?></div>
                    <div><span>Created</span><?php echo $this->when( $created_at ); ?></div>
                    <div><span>First contact</span><?php echo $m['first_contact_at'] ? $this->when( $m['first_contact_at'] ) . ' <span class="sk-muted">by ' . esc_html( $this->user_name( $m['first_contact_by'] ) ) . '</span>' : '<span class="sk-overdue">Not yet contacted</span>'; ?></div>
                    <div><span>Response time</span><?php echo esc_html( $response ); ?></div>
                    <div><span>Last activity</span><?php echo $this->when( $m['last_activity_at'] ); ?></div>
                </div>

                <?php if ( $can_edit && ! $closed ) : ?>
                <div class="sk-actions">
                    <?php if ( ! $m['first_contact_at'] ) : $this->form_open( $lead_id, 'contacted' ); ?>
                        <label>Channel
                            <select name="channel">
                                <?php foreach ( Activities::contact_types() as $t ) : ?>
                                    <option value="<?php echo esc_attr( $t ); ?>"><?php echo esc_html( Activities::types()[ $t ] ); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <button type="submit" class="button button-primary">Mark as contacted</button>
                    </form><?php endif; ?>

                    <?php $this->form_open( $lead_id, 'follow_up' ); ?>
                        <label>Follow-up<input type="datetime-local" name="follow_up_at" required value="<?php echo $fu_ts ? esc_attr( wp_date( 'Y-m-d\TH:i', $fu_ts ) ) : ''; ?>"></label>
                        <label>Next action<input type="text" name="next_action" placeholder="e.g. Send brochure" value="<?php echo esc_attr( $m['next_action'] ); ?>"></label>
                        <button type="submit" class="button">Set follow-up</button>
                    </form>

                    <?php $this->form_open( $lead_id, 'status' ); ?>
                        <label>Stage
                            <select name="status" id="sk-stage">
                                <?php foreach ( $stages as $k => $label ) :
                                    if ( $k === 'inspection_scheduled' && $status !== 'inspection_scheduled' ) continue;
                                    $dis = ( $k === 'won' && ! $can_won ) || ( $k === 'lost' && ! $can_lost ); ?>
                                    <option value="<?php echo esc_attr( $k ); ?>" <?php selected( $status, $k ); disabled( $dis ); ?>><?php echo esc_html( $label ); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label id="sk-lost-wrap" style="display:none">Loss reason
                            <select name="lost_reason">
                                <option value="">— select —</option>
                                <?php foreach ( Leads_Service::lost_reasons() as $k => $label ) : ?>
                                    <option value="<?php echo esc_attr( $k ); ?>"><?php echo esc_html( $label ); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <button type="submit" class="button">Update stage</button>
                    </form>

                    <?php if ( $can_assign ) : $this->form_open( $lead_id, 'assign' ); ?>
                        <label>Assign to
                            <select name="owner">
                                <option value="">— select —</option>
                                <?php foreach ( get_users( [ 'role__in' => [ 'administrator', 'skelstem_manager', 'skelstem_sales', 'skelstem_marketing' ] ] ) as $u ) : ?>
                                    <option value="<?php echo (int) $u->ID; ?>" <?php selected( (int) $m['owner'], $u->ID ); ?>><?php echo esc_html( $u->display_name ); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <button type="submit" class="button">Assign</button>
                    </form><?php endif; ?>
                </div>
                <?php endif; ?>
            </div>

            <!-- REFERRAL ATTRIBUTION -->
            <?php if ( $can_edit ) : ?>
            <div class="sk-card">
                <h2>Referral attribution</h2>
                <p class="sk-muted">Record an external realtor who introduced this prospect. This is for internal attribution; it does not create a realtor account.</p>
                <?php $this->form_open( $lead_id, 'referral' ); ?>
                    <label>Realtor name<input type="text" name="referral_agent" maxlength="120" value="<?php echo esc_attr( $m['referral_agent'] ); ?>"></label>
                    <label>Brokerage<input type="text" name="referral_brokerage" maxlength="120" value="<?php echo esc_attr( $m['referral_brokerage'] ); ?>"></label>
                    <button type="submit" class="button">Save referral details</button>
                </form>
            </div>
            <?php endif; ?>

            <!-- QUALIFICATION (auto-save) -->
            <div class="sk-card" id="sk-qual">
                <div class="sk-qhead">
                    <h2 style="margin:0">Qualification</h2>
                    <?php if ( ! $q_disabled ) : ?><span class="sk-save sk-save--ok" data-sk-status>Saved</span><?php endif; ?>
                </div>
                <p class="sk-muted" style="margin:4px 0 12px"><?php echo $q_disabled ? 'Read-only.' : 'Changes save automatically.'; ?></p>
                <div class="sk-qgrid">
                    <label>Budget min (₦)<input type="text" inputmode="numeric" data-sk-field="budget_min" value="<?php echo $q['budget_min'] !== '' ? esc_attr( number_format( (float) $q['budget_min'] ) ) : ''; ?>" <?php disabled( $q_disabled ); ?>></label>
                    <label>Budget max (₦)<input type="text" inputmode="numeric" data-sk-field="budget_max" value="<?php echo $q['budget_max'] !== '' ? esc_attr( number_format( (float) $q['budget_max'] ) ) : ''; ?>" <?php disabled( $q_disabled ); ?>></label>
                    <label>Preferred area<input type="text" data-sk-field="area" value="<?php echo esc_attr( $q['area'] ); ?>" placeholder="e.g. Lekki Phase 1" <?php disabled( $q_disabled ); ?>></label>
                    <label>Property type<?php $this->select( 'property_type', Leads_Service::property_types(), $q['property_type'], $q_disabled ); ?></label>
                    <label>Timeline<?php $this->select( 'timeline', Leads_Service::timelines(), $q['timeline'], $q_disabled ); ?></label>
                    <label>Readiness<?php $this->select( 'readiness', Leads_Service::readiness_levels(), $q['readiness'], $q_disabled ); ?></label>
                    <label class="sk-qwide">Additional requirements<textarea rows="3" maxlength="2000" data-sk-field="requirements" placeholder="Other needs, preferences, or constraints" <?php disabled( $q_disabled ); ?>><?php echo esc_textarea( $q['requirements'] ); ?></textarea></label>
                </div>
                <div data-sk-errors></div>
                <div class="sk-notice" data-sk-notice style="display:none"></div>
            </div>

            <!-- FOLLOW-UP -->
            <div class="sk-card">
                <h2>Follow-up</h2>
                <?php if ( $fu_ts ) : ?>
                    <p class="<?php echo $overdue ? 'sk-overdue' : ''; ?>">Due: <?php echo $this->when( $m['next_follow_up'] ); ?><?php if ( $m['next_action'] ) : ?> &mdash; <?php echo esc_html( $m['next_action'] ); ?><?php endif; ?></p>
                    <?php if ( $can_edit ) : $this->form_open( $lead_id, 'follow_up_done' ); ?><button type="submit" class="button">Mark follow-up done</button></form><?php endif; ?>
                <?php else : ?>
                    <p class="sk-muted">No follow-up scheduled. Every active lead should have a next step.</p>
                <?php endif; ?>
            </div>

            <?php \SKELSTEM\Deals\Deal_Desk::render_lead_summary( $lead_id ); ?>

            <!-- ACTIVITIES -->
            <div class="sk-card">
                <h2>Activities</h2>
                <?php if ( $can_edit && ! $closed ) : $this->form_open( $lead_id, 'activity', 'margin-bottom:8px' ); ?>
                    <label>Type
                        <select name="type">
                            <?php foreach ( Activities::types() as $k => $label ) : if ( $k === 'system' ) continue; ?>
                                <option value="<?php echo esc_attr( $k ); ?>"><?php echo esc_html( $label ); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label>Outcome
                        <select name="outcome">
                            <option value="">—</option>
                            <?php foreach ( Activities::outcomes() as $k => $label ) : ?>
                                <option value="<?php echo esc_attr( $k ); ?>"><?php echo esc_html( $label ); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label>Note<input type="text" name="note" placeholder="What happened?" style="min-width:320px"></label>
                    <button type="submit" class="button button-primary">Log activity</button>
                </form><?php endif; ?>

                <?php if ( empty( $activities ) ) : ?>
                    <p class="sk-muted">No activity yet.</p>
                <?php else : ?>
                    <ul class="sk-timeline">
                    <?php foreach ( $activities as $a ) : ?>
                        <li>
                            <span class="sk-tl-type sk-tl-type--<?php echo esc_attr( $a['type'] ); ?>"><?php echo esc_html( Activities::types()[ $a['type'] ] ?? $a['type'] ); ?></span>
                            <?php if ( $a['outcome'] ) : ?><strong><?php echo esc_html( Activities::outcomes()[ $a['outcome'] ] ?? $a['outcome'] ); ?></strong> &middot; <?php endif; ?>
                            <?php echo esc_html( $a['note'] ); ?>
                            <div class="sk-muted" style="font-size:12px;margin-top:2px;"><?php echo esc_html( $a['user'] ); ?> &middot; <?php echo $this->when( $a['created_at'] ); ?></div>
                        </li>
                    <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>

            <!-- INSPECTIONS -->
            <div class="sk-card">
                <h2>Inspections</h2>
                <?php \SKELSTEM\Leads\Inspections::render_for_lead( $lead_id, Permission::can( 'bos_edit_leads', $lead ) && current_user_can( 'bos_manage_inspections' ) ); ?>
            </div>

            <!-- NOTES -->
            <div class="sk-card">
                <h2>Enquiry message</h2>
                <div style="white-space:pre-wrap;"><?php echo $m['message'] ? esc_html( $m['message'] ) : '<span class="sk-muted">No message submitted.</span>'; ?></div>
            </div>

            <!-- OUTCOME -->
            <div class="sk-card <?php echo $closed ? '' : 'sk-done'; ?>">
                <h2>Deal outcome</h2>
                <?php if ( $status === 'won' ) : ?>
                    <p><strong style="color:#1e6e1e">Won</strong></p>
                <?php elseif ( $status === 'lost' ) : ?>
                    <p><strong style="color:#8a1f1f">Lost</strong> &mdash; <?php echo esc_html( Leads_Service::lost_reasons()[ $m['lost_reason'] ] ?? ( $m['lost_reason'] ?: 'No reason recorded' ) ); ?></p>
                <?php else : ?>
                    <p class="sk-muted">Open. Outcome is recorded when the lead is moved to Won or Lost.</p>
                <?php endif; ?>

                <?php if ( $closed && $can_reopen ) : $this->form_open( $lead_id, 'reopen', 'margin-top:12px;padding-top:12px;border-top:1px solid #f0f0f1' ); ?>
                    <label>Reopen into
                        <select name="status">
                            <?php foreach ( [ 'negotiation', 'qualified', 'contacted', 'new' ] as $k ) : ?>
                                <option value="<?php echo esc_attr( $k ); ?>"><?php echo esc_html( $stages[ $k ] ); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label>Reason (required)<input type="text" name="note" required placeholder="Why is this being reopened?" style="min-width:320px"></label>
                    <button type="submit" class="button">Reopen lead</button>
                </form>
                <p class="sk-muted" style="margin-top:8px;font-size:12px">Reopening is logged in the timeline and audit history.</p>
                <?php elseif ( $closed ) : ?>
                    <p class="sk-muted" style="font-size:12px">Only a manager or admin can reopen a closed lead.</p>
                <?php endif; ?>
            </div>
        </div>

        <script>
        (function(){
            var s = document.getElementById('sk-stage'), w = document.getElementById('sk-lost-wrap');
            if (!s || !w) return;
            function t(){ w.style.display = s.value === 'lost' ? '' : 'none'; }
            s.addEventListener('change', t); t();
        })();
        </script>
        <?php
    }
}

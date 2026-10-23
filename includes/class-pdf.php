<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

use TCPDF;

/**
 * PDF Generation
 * Handles PDF ticket generation
 */
class PDF_Generator {

    public static function init() {
        // Handle PDF downloads
        add_action('template_redirect', [__CLASS__, 'handle_download']);
    }

    /**
     * Handle ticket PDF download
     */
    public static function handle_download() {
        if (!isset($_GET['download_ticket'])) {
            return;
        }

        $ticket_id = (int) $_GET['download_ticket'];

        if (!is_user_logged_in()) {
            wp_redirect(wp_login_url(add_query_arg('download_ticket', $ticket_id)));
            exit;
        }

        global $wpdb;

        $ticket = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}gps_tickets WHERE id = %d",
            $ticket_id
        ));

        if (!$ticket) {
            wp_die(__('Ticket not found.', 'gps-courses'));
        }

        // The buyer or the designated attendee may download it
        $uid        = get_current_user_id();
        $designated = isset($ticket->designated_attendee_id) ? (int) $ticket->designated_attendee_id : 0;
        if ((int) $ticket->user_id !== $uid && $designated !== $uid && !current_user_can('manage_options')) {
            wp_die(__('Unauthorized access.', 'gps-courses'));
        }

        self::generate_ticket_pdf($ticket);
        exit;
    }

    /** GPS colours (RGB) */
    const NAVY  = [19, 37, 77];
    const GOLD  = [176, 141, 79];
    const INK   = [23, 33, 58];
    const MUTED = [91, 104, 128];
    const LINE  = [227, 231, 238];

    /**
     * Generate ticket PDF
     */
    public static function generate_ticket_pdf($ticket) {
        $event = get_post($ticket->event_id);
        $pdf   = self::new_document($event ? 'Course ticket - ' . $event->post_title : 'Course ticket');
        self::render_ticket_page($pdf, $ticket);

        $filename = sanitize_file_name('ticket-' . $ticket->ticket_code . '.pdf');
        $pdf->Output($filename, 'D');
    }

    /** Letter portrait, no TCPDF header/footer */
    protected static function new_document($title) {
        $pdf = new TCPDF('P', 'mm', 'LETTER', true, 'UTF-8', false);
        $pdf->SetCreator('GPS Courses');
        $pdf->SetAuthor('GPS Dental Training');
        $pdf->SetTitle($title);
        $pdf->SetSubject('Course ticket');
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetMargins(15, 15, 15);
        $pdf->SetAutoPageBreak(false);
        return $pdf;
    }

    /** Local path of an uploaded image URL ('' when missing or SVG) */
    protected static function upload_path($url) {
        if (!$url) {
            return '';
        }
        $uploads = wp_upload_dir();
        $path    = str_replace($uploads['baseurl'], $uploads['basedir'], (string) $url);
        return ($path !== $url && file_exists($path) && !preg_match('/\.svg$/i', $path)) ? $path : '';
    }

    protected static function set_rgb($pdf, $what, array $c) {
        if ('fill' === $what) {
            $pdf->SetFillColor($c[0], $c[1], $c[2]);
        } elseif ('draw' === $what) {
            $pdf->SetDrawColor($c[0], $c[1], $c[2]);
        } else {
            $pdf->SetTextColor($c[0], $c[1], $c[2]);
        }
    }

    /** One ticket on its own page (single download and batch) */
    public static function render_ticket_page($pdf, $ticket) {
        global $wpdb;

        $event_id = (int) $ticket->event_id;
        $event    = get_post($event_id);
        $title    = $event ? html_entity_decode(wp_strip_all_tags($event->post_title), ENT_QUOTES, 'UTF-8') : '';

        // When
        if (class_exists(__NAMESPACE__ . '\\Course_Stage')) {
            list($start, $end) = Course_Stage::dates($event_id);
        } else {
            $start = (string) get_post_meta($event_id, '_gps_start_date', true);
            $end   = (string) get_post_meta($event_id, '_gps_end_date', true);
        }
        $when = '';
        if ($start) {
            $s = strtotime($start);
            $e = $end ? strtotime($end) : $s;
            if (date('Y-m-d', $s) === date('Y-m-d', $e)) {
                $when = date_i18n('l, F j, Y', $s);
            } elseif (date('Y-m', $s) === date('Y-m', $e)) {
                $when = date_i18n('F j', $s) . '–' . date_i18n('j, Y', $e);
            } else {
                $when = date_i18n('F j', $s) . ' – ' . date_i18n('F j, Y', $e);
            }
        }
        $t_start = (string) get_post_meta($event_id, '_gps_start_time', true);
        $t_end   = (string) get_post_meta($event_id, '_gps_end_time', true);
        $times   = class_exists(__NAMESPACE__ . '\\Hero_Slider') ? Hero_Slider::time_range($t_start, $t_end) : '';

        // Where
        $venue   = trim((string) get_post_meta($event_id, '_gps_venue', true));
        $address = trim((string) get_post_meta($event_id, '_gps_address', true));
        $city    = trim((string) get_post_meta($event_id, '_gps_city', true));
        $state   = trim((string) get_post_meta($event_id, '_gps_state', true));
        $zip     = trim((string) get_post_meta($event_id, '_gps_zip', true));
        $line2   = trim(trim($city . ($state ? ', ' . $state : ''), ', ') . ($zip ? ' ' . $zip : ''));
        if ('' !== $address && '' !== $city && false !== stripos($address, $city)) {
            $line2 = '';
        }
        $where_sub = implode(', ', array_filter([$address, $line2]));

        // CE credits
        $ce_num = (float) get_post_meta($event_id, '_gps_ce_credits', true);
        $ce     = $ce_num > 0 ? (class_exists(__NAMESPACE__ . '\\Credits') ? Credits::format($ce_num) : (string) $ce_num) : '';

        $type      = !empty($ticket->ticket_type_id) ? get_the_title((int) $ticket->ticket_type_id) : '';
        $type      = html_entity_decode(wp_strip_all_tags((string) $type), ENT_QUOTES, 'UTF-8');
        // "Course title – Early Bird": keep only the ticket name
        $parts = preg_split('/\s+[–—-]\s+/u', $type);
        if (count($parts) > 1) {
            $type = trim((string) end($parts));
        }
        $attendee  = Tickets_Admin::get_effective_attendee($ticket);
        $buyer     = trim((string) $ticket->attendee_name);
        $bought_by = (!empty($ticket->designated_attendee_email)
            && 0 !== strcasecmp((string) $ticket->designated_attendee_email, (string) $ticket->attendee_email)
            && '' !== $buyer) ? $buyer : '';

        $checked_in = $wpdb->get_var($wpdb->prepare(
            "SELECT checked_in_at FROM {$wpdb->prefix}gps_attendance WHERE ticket_id = %d ORDER BY checked_in_at DESC LIMIT 1",
            $ticket->id
        ));

        $pdf->AddPage();
        $W  = $pdf->getPageWidth();
        $L  = 15;
        $R  = $W - 15;
        $CW = $R - $L;

        // Header band with the certificate logo (white on navy)
        self::set_rgb($pdf, 'fill', self::NAVY);
        $pdf->Rect(0, 0, $W, 44, 'F');
        $logo = '';
        if (class_exists(__NAMESPACE__ . '\\Certificate_Settings')) {
            $logo_url = (string) Certificate_Settings::get('logo', '');
            $logo     = self::upload_path($logo_url);
        }
        if ($logo) {
            $size = @getimagesize($logo);
            $w    = ($size && $size[1]) ? min(70, 16 * $size[0] / $size[1]) : 60;
            $pdf->Image($logo, $L, 14, $w, 0, '', '', '', false, 300);
        } else {
            $pdf->SetTextColor(255, 255, 255);
            $pdf->SetFont('helvetica', 'B', 18);
            $pdf->SetXY($L, 14);
            $pdf->Cell(90, 9, 'GPS DENTAL', 0, 2, 'L');
            $pdf->SetFont('helvetica', '', 8);
            $pdf->Cell(90, 5, 'T R A I N I N G', 0, 0, 'L');
        }
        self::set_rgb($pdf, 'text', self::GOLD);
        $pdf->SetFont('helvetica', 'B', 9);
        $pdf->SetXY($R - 80, 15);
        $pdf->Cell(80, 5, 'COURSE TICKET', 0, 2, 'R');
        $pdf->SetTextColor(255, 255, 255);
        $pdf->SetFont('helvetica', 'B', 13);
        // Never wider than the right side of the band (squeezed if long)
        $pdf->Cell(80, 8, $type ? $type : 'Admission', 0, 0, 'R', false, '', 1);

        // Course title
        self::set_rgb($pdf, 'text', self::NAVY);
        $pdf->SetFont('helvetica', 'B', 20);
        $pdf->SetXY($L, 56);
        $pdf->MultiCell($CW, 9, $title, 0, 'L');
        $y = $pdf->GetY() + 6;

        // When / Where / CE credits
        $cols = [
            ['WHEN', $when ? $when : '—', $times],
            ['WHERE', $venue ? $venue : ($city ? $city : '—'), $where_sub],
            ['CE CREDITS', $ce ? $ce . ' CE' : '—', 'PACE · Provider #421027'],
        ];
        $gap = 5;
        $bw  = ($CW - 2 * $gap) / 3;
        $bh  = 30;
        foreach ($cols as $i => $c) {
            $x = $L + $i * ($bw + $gap);
            self::set_rgb($pdf, 'draw', self::LINE);
            $pdf->SetFillColor(247, 248, 251);
            $pdf->RoundedRect($x, $y, $bw, $bh, 3, '1111', 'DF');
            $pdf->SetXY($x + 5, $y + 4);
            self::set_rgb($pdf, 'text', self::GOLD);
            $pdf->SetFont('helvetica', 'B', 7.5);
            $pdf->Cell($bw - 10, 4, $c[0], 0, 2, 'L');
            self::set_rgb($pdf, 'text', self::INK);
            $pdf->SetFont('helvetica', 'B', 10.5);
            $pdf->MultiCell($bw - 10, 5, $c[1], 0, 'L', false, 1, $x + 5, $y + 9.5, true, 0, false, true, 10, 'T', true);
            if ($c[2]) {
                self::set_rgb($pdf, 'text', self::MUTED);
                $pdf->SetFont('helvetica', '', 8.5);
                $pdf->MultiCell($bw - 10, 4, $c[2], 0, 'L', false, 1, $x + 5, $y + 20, true, 0, false, true, 8, 'T', true);
            }
        }
        $y += $bh + 12;

        // Attendee (left) and QR (right)
        $qr_size = 62;
        $left_w  = $CW - $qr_size - 14;
        $pdf->SetXY($L, $y);
        self::set_rgb($pdf, 'text', self::GOLD);
        $pdf->SetFont('helvetica', 'B', 7.5);
        $pdf->Cell($left_w, 4, 'ATTENDEE', 0, 2, 'L');
        self::set_rgb($pdf, 'text', self::NAVY);
        $pdf->SetFont('helvetica', 'B', 18);
        $pdf->MultiCell($left_w, 8, (string) $attendee->name, 0, 'L');
        $pdf->SetX($L);
        self::set_rgb($pdf, 'text', self::MUTED);
        $pdf->SetFont('helvetica', '', 10.5);
        $pdf->Cell($left_w, 6, (string) $attendee->email, 0, 2, 'L');
        if ($bought_by) {
            $pdf->SetFont('helvetica', 'I', 9);
            $pdf->Cell($left_w, 5, 'Purchased by ' . $bought_by, 0, 2, 'L');
        }
        $pdf->Ln(4);
        $pdf->SetX($L);
        self::set_rgb($pdf, 'text', self::GOLD);
        $pdf->SetFont('helvetica', 'B', 7.5);
        $pdf->Cell($left_w, 4, 'TICKET CODE', 0, 2, 'L');
        self::set_rgb($pdf, 'text', self::INK);
        $pdf->SetFont('courier', 'B', 12);
        $pdf->Cell($left_w, 7, (string) $ticket->ticket_code, 0, 2, 'L');
        $pdf->Ln(3);
        $pdf->SetX($L);
        self::set_rgb($pdf, 'text', self::MUTED);
        $pdf->SetFont('helvetica', '', 9.5);
        $pdf->MultiCell($left_w, 5, 'Show the QR code at check-in on the course day, on your phone or printed. One ticket admits one person.', 0, 'L');
        $left_end = $pdf->GetY();

        $qr_file = QRCodeGenerator::get_qr_code_path($ticket->qr_code_path);
        $qx      = $R - $qr_size;
        self::set_rgb($pdf, 'draw', self::LINE);
        $pdf->RoundedRect($qx - 4, $y - 4, $qr_size + 8, $qr_size + 8, 3, '1111', 'D');
        if ($qr_file && file_exists($qr_file)) {
            $pdf->Image($qr_file, $qx, $y, $qr_size, $qr_size, 'PNG');
        }
        $pdf->SetXY($qx - 4, $y + $qr_size + 6);
        self::set_rgb($pdf, 'text', self::MUTED);
        $pdf->SetFont('helvetica', '', 8);
        $pdf->Cell($qr_size + 8, 4, 'Scan at check-in', 0, 0, 'C');

        $y = max($left_end, $y + $qr_size + 12) + 8;

        // Already checked in
        if ($checked_in) {
            $pdf->SetFillColor(227, 242, 234);
            $pdf->SetDrawColor(185, 220, 199);
            $pdf->RoundedRect($L, $y, $CW, 12, 3, '1111', 'DF');
            $pdf->SetXY($L, $y + 3);
            $pdf->SetTextColor(20, 92, 58);
            $pdf->SetFont('helvetica', 'B', 10.5);
            $pdf->Cell($CW, 6, 'Checked in · ' . date_i18n('F j, Y g:i a', strtotime($checked_in)), 0, 0, 'C');
        }

        // Footer
        $fy = $pdf->getPageHeight() - 26;
        self::set_rgb($pdf, 'draw', self::LINE);
        $pdf->Line($L, $fy, $R, $fy);
        $contact = (class_exists(__NAMESPACE__ . '\\Course_Page') && method_exists(__NAMESPACE__ . '\\Course_Page', 'contact_email'))
            ? Course_Page::contact_email()
            : get_option('admin_email');
        $pdf->SetXY($L, $fy + 4);
        self::set_rgb($pdf, 'text', self::MUTED);
        $pdf->SetFont('helvetica', '', 8.5);
        $pdf->Cell($CW, 4.5, 'GPS Dental Training · ' . preg_replace('#^https?://#', '', home_url()), 0, 2, 'C');
        $pdf->Cell($CW, 4.5, 'Questions? ' . $contact . ' · Your tickets are also in My Account › My Tickets', 0, 2, 'C');
        $pdf->SetFont('helvetica', '', 7.5);
        $pdf->Cell($CW, 4.5, 'Generated ' . date_i18n('F j, Y g:i a', current_time('timestamp')), 0, 0, 'C');
    }

    /**
     * Generate PDF for multiple tickets (batch)
     */
    public static function generate_batch_pdf($ticket_ids) {
        if (empty($ticket_ids)) {
            return false;
        }

        global $wpdb;
        $pdf = self::new_document('Course tickets');

        foreach ($ticket_ids as $ticket_id) {
            $ticket = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}gps_tickets WHERE id = %d",
                $ticket_id
            ));
            if ($ticket) {
                self::render_ticket_page($pdf, $ticket);
            }
        }

        $filename = 'tickets-batch-' . time() . '.pdf';
        $pdf->Output($filename, 'D');
    }
}

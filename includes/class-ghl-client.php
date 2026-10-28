<?php
namespace GPSC;

if (!defined('ABSPATH')) exit;

/**
 * GoHighLevel API client (direct sync).
 *
 * Talks to https://services.leadconnectorhq.com with the location-level
 * Private Integration token defined in wp-config.php:
 *   define('GPSC_GHL_TOKEN', '…');        // never stored in the database, never logged
 *   define('GPSC_GHL_LOCATION_ID', '…');
 *
 * Every call returns a result array:
 *   ['ok' => bool, 'code' => int (0: no answer), 'body' => array, 'error' => string, 'retry_after' => int seconds]
 * The caller decides what to retry: 429 / 5xx / no answer are temporary
 * (is_temporary()), any other 4xx is not.
 *
 * Custom field IDs are resolved by their fieldKey (contact.role…) from the
 * location's field list (cached), so a renamed field keeps working; the IDs
 * below are only the fallback when the list cannot be read.
 *
 * Tests replace the transport with the pre_http_request filter.
 */
class GHL_Client {

    const BASE        = 'https://services.leadconnectorhq.com';
    const VERSION     = '2021-07-28';
    const TIMEOUT     = 12; // a job makes up to ~8 calls: stay well inside max_execution_time
    const T_FIELDS    = 'gpsc_ghl_fields';
    const T_PIPELINES = 'gpsc_ghl_pipelines';

    /** fieldKey => fallback ID (GPS Dental Training location). */
    const FIELD_IDS = [
        'contact.role'               => 'e5eErF0CWymggjLBtq8f',
        'contact.topics_of_interest' => 'LXyy2XVDyuJdrjNeMNmd',
        'contact.marketing_consent'  => 'J7lXZbLpPTrAromqLmqE',
        'contact.ce_credits_total'   => 'p1fZeegrbYBy9apVUGzw',
        'contact.courses_bought'     => '6U63N7wIUTDP2pQGfDoD',
        'contact.courses_attended'   => 'cdkveCk6WQiZlQ9lsyHj',
        'contact.last_course'        => 'kaYvDo1uYL1b3HInpaaL',
        'contact.last_course_date'   => 'iTx8eiCfgNmDS0i1FdJj',
        'contact.customer_since'     => 'GU0EmL6weBiChKflDIJV',
        'contact.review_link'        => 'FswA2fLMiNxiWIsvRYa1',
        'contact.last_review_rating' => 'GhLswnIdpKClPn73KdLx',
        'contact.wp_user_id'         => 'CVVF3z8p8HE6gsyyIamQ',
        'contact.speciality'         => 'nmJVAKybOvQrU0xQXKSc',
        'contact.practice'           => 'oCLWXEfElF1jI60GXFzC',
    ];

    /** Token and location are both defined in wp-config.php. */
    public static function is_configured() {
        return '' !== self::token() && '' !== self::location_id();
    }

    protected static function token() {
        return defined('GPSC_GHL_TOKEN') ? trim((string) GPSC_GHL_TOKEN) : '';
    }

    public static function location_id() {
        return defined('GPSC_GHL_LOCATION_ID') ? trim((string) GPSC_GHL_LOCATION_ID) : '';
    }

    /* ============================================================
     * Transport
     * ============================================================ */

    /**
     * One API call.
     *
     * @param string     $method GET | POST | PUT | DELETE
     * @param string     $path   '/contacts/upsert' (query string allowed)
     * @param array|null $body   JSON body (DELETE may carry one: the tag removal does)
     * @return array result (see class docblock)
     */
    public static function request($method, $path, $body = null) {
        if (!self::is_configured()) {
            return self::result(false, 0, [], __('GPSC_GHL_TOKEN / GPSC_GHL_LOCATION_ID are not defined in wp-config.php.', 'gps-courses'));
        }
        $args = [
            'method'  => strtoupper((string) $method),
            'timeout' => self::TIMEOUT,
            'headers' => [
                'Authorization' => 'Bearer ' . self::token(),
                /**
                 * Filters the API version header (verified with 2021-07-28).
                 */
                'Version'       => (string) apply_filters('gpsc_ghl_api_version', self::VERSION),
                'Accept'        => 'application/json',
                'Content-Type'  => 'application/json',
            ],
        ];
        if (null !== $body) {
            $args['body'] = wp_json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        $response = wp_remote_request(self::BASE . $path, $args);
        if (is_wp_error($response)) {
            // The message of a transport error never contains the headers (no token)
            return self::result(false, 0, [], self::short($response->get_error_message()));
        }
        $code    = (int) wp_remote_retrieve_response_code($response);
        $raw     = (string) wp_remote_retrieve_body($response);
        $decoded = '' !== $raw ? json_decode($raw, true) : [];
        $decoded = is_array($decoded) ? $decoded : [];
        $ok      = $code >= 200 && $code < 300;
        $error   = '';
        $retry   = 0;
        if (!$ok) {
            $error = self::error_text($decoded, $code);
            $after = wp_remote_retrieve_header($response, 'retry-after');
            if (is_array($after)) {
                $after = reset($after);
            }
            $retry = is_numeric($after) ? max(0, (int) $after) : 0;
        }
        return self::result($ok, $code, $decoded, $error, $retry);
    }

    protected static function result($ok, $code, array $body, $error = '', $retry_after = 0) {
        return ['ok' => (bool) $ok, 'code' => (int) $code, 'body' => $body, 'error' => (string) $error, 'retry_after' => (int) $retry_after];
    }

    /** No answer, rate limit or a server error: worth retrying later. */
    public static function is_temporary(array $result) {
        $code = isset($result['code']) ? (int) $result['code'] : 0;
        return 0 === $code || 408 === $code || 429 === $code || $code >= 500;
    }

    /** A short error line from a GHL error body (no request data echoed). */
    protected static function error_text(array $body, $code) {
        $msg = '';
        if (isset($body['message'])) {
            $msg = is_array($body['message']) ? implode('; ', array_map('strval', array_filter($body['message'], 'is_scalar'))) : (string) $body['message'];
        } elseif (isset($body['error']) && is_scalar($body['error'])) {
            $msg = (string) $body['error'];
        }
        return self::short(trim(sprintf('HTTP %d %s', (int) $code, $msg)));
    }

    protected static function short($text) {
        $text = preg_replace('/Bearer\s+\S+/i', 'Bearer ***', (string) $text); // belt and braces
        return function_exists('mb_substr') ? mb_substr($text, 0, 240) : substr($text, 0, 240);
    }

    /* ============================================================
     * Contacts
     * ============================================================ */

    /**
     * Create or update a contact by email (no tags here: the upsert may replace them).
     *
     * @param array $contact email, firstName, lastName, phone, state, source…
     * @param array $fields  fieldKey (contact.role) => value
     * @return array result + 'contact_id', 'new'
     */
    public static function upsert_contact(array $contact, array $fields = []) {
        unset($contact['tags']);
        $body = array_merge(['locationId' => self::location_id()], array_filter($contact, function ($v) {
            return null !== $v && '' !== $v;
        }));
        $custom = self::custom_fields_payload($fields);
        if ($custom) {
            $body['customFields'] = $custom;
        }
        $res = self::request('POST', '/contacts/upsert', $body);
        $res['contact_id'] = isset($res['body']['contact']['id']) ? (string) $res['body']['contact']['id'] : '';
        $res['new']        = !empty($res['body']['new']);
        if ($res['ok'] && '' === $res['contact_id']) {
            $res['ok']    = false;
            $res['error'] = __('GoHighLevel did not return the contact ID.', 'gps-courses');
        }
        return $res;
    }

    public static function add_tags($contact_id, array $tags) {
        $tags = self::clean_tags($tags);
        if (!$tags) {
            return self::result(true, 200, []);
        }
        return self::request('POST', '/contacts/' . rawurlencode((string) $contact_id) . '/tags', ['tags' => $tags]);
    }

    public static function remove_tags($contact_id, array $tags) {
        $tags = self::clean_tags($tags);
        if (!$tags) {
            return self::result(true, 200, []);
        }
        return self::request('DELETE', '/contacts/' . rawurlencode((string) $contact_id) . '/tags', ['tags' => $tags]);
    }

    /** Email Do Not Disturb on (true) or off (false). */
    public static function set_dnd_email($contact_id, $on) {
        return self::request('PUT', '/contacts/' . rawurlencode((string) $contact_id), [
            'dndSettings' => ['Email' => ['status' => $on ? 'active' : 'inactive', 'message' => $on ? 'Unsubscribed on gpsdentaltraining.com' : '']],
        ]);
    }

    /** Lower case, trimmed, unique, non-empty tags. */
    public static function clean_tags(array $tags) {
        $out = [];
        foreach ($tags as $t) {
            $t = strtolower(trim((string) $t));
            if ('' !== $t) {
                $out[$t] = $t;
            }
        }
        return array_values($out);
    }

    /* ============================================================
     * Custom fields
     * ============================================================ */

    /**
     * The location's contact fields: fieldKey => ['id' => …, 'type' => dataType] (cached 12 h).
     *
     * @param bool $refresh skip the cache
     */
    public static function custom_fields($refresh = false) {
        $cached = $refresh ? false : get_transient(self::T_FIELDS);
        if (is_array($cached)) {
            return $cached;
        }
        $map = [];
        $res = self::request('GET', '/locations/' . rawurlencode(self::location_id()) . '/customFields?model=contact');
        if ($res['ok'] && isset($res['body']['customFields']) && is_array($res['body']['customFields'])) {
            foreach ($res['body']['customFields'] as $f) {
                if (!is_array($f) || empty($f['id']) || empty($f['fieldKey'])) {
                    continue;
                }
                $map[(string) $f['fieldKey']] = ['id' => (string) $f['id'], 'type' => isset($f['dataType']) ? (string) $f['dataType'] : ''];
            }
            set_transient(self::T_FIELDS, $map, 12 * HOUR_IN_SECONDS);
            return $map;
        }
        // Not readable now: fallback IDs, cached briefly so a failing list is not asked for every job
        foreach (self::FIELD_IDS as $key => $id) {
            $map[$key] = ['id' => $id, 'type' => ''];
        }
        set_transient(self::T_FIELDS, $map, 10 * MINUTE_IN_SECONDS);
        return $map;
    }

    /** ID of a field by its key, or '' when the location does not have it. */
    public static function field_id($key) {
        $map = self::custom_fields();
        if (isset($map[$key]['id'])) {
            return $map[$key]['id'];
        }
        return isset(self::FIELD_IDS[$key]) ? self::FIELD_IDS[$key] : '';
    }

    /** dataType of a field ('' unknown). */
    public static function field_type($key) {
        $map = self::custom_fields();
        return isset($map[$key]['type']) ? strtoupper($map[$key]['type']) : '';
    }

    /**
     * [{id, field_value}] from fieldKey => value. Lists go as arrays to
     * multiple-choice fields and as a comma list to text fields.
     */
    public static function custom_fields_payload(array $fields) {
        $out = [];
        foreach ($fields as $key => $value) {
            $id = self::field_id((string) $key);
            if ('' === $id || null === $value) {
                continue;
            }
            if (is_array($value)) {
                $value = in_array(self::field_type((string) $key), ['MULTIPLE_OPTIONS', 'CHECKBOX'], true)
                    ? array_values(array_map('strval', $value))
                    : implode(', ', array_map('strval', $value));
            }
            $out[] = ['id' => $id, 'field_value' => $value];
        }
        return $out;
    }

    /* ============================================================
     * Pipelines and opportunities
     * ============================================================ */

    /**
     * The location's pipelines: [['id', 'name', 'stages' => [['id', 'name']…]]…] (cached 1 h).
     *
     * @return array|null null when they cannot be read
     */
    public static function pipelines($refresh = false) {
        $cached = $refresh ? false : get_transient(self::T_PIPELINES);
        if (is_array($cached)) {
            return $cached;
        }
        $res = self::request('GET', '/opportunities/pipelines?locationId=' . rawurlencode(self::location_id()));
        if (!$res['ok'] || !isset($res['body']['pipelines']) || !is_array($res['body']['pipelines'])) {
            return null;
        }
        $out = [];
        foreach ($res['body']['pipelines'] as $p) {
            if (!is_array($p) || empty($p['id'])) {
                continue;
            }
            $stages = [];
            foreach (isset($p['stages']) && is_array($p['stages']) ? $p['stages'] : [] as $s) {
                if (is_array($s) && !empty($s['id'])) {
                    $stages[] = ['id' => (string) $s['id'], 'name' => isset($s['name']) ? (string) $s['name'] : (string) $s['id']];
                }
            }
            $out[] = ['id' => (string) $p['id'], 'name' => isset($p['name']) ? (string) $p['name'] : (string) $p['id'], 'stages' => $stages];
        }
        set_transient(self::T_PIPELINES, $out, HOUR_IN_SECONDS);
        return $out;
    }

    /**
     * Opportunities of a contact in a pipeline.
     *
     * @return array result + 'opportunities' => [[id, name, pipelineStageId, status, monetaryValue]…]
     */
    public static function find_opportunities($contact_id, $pipeline_id) {
        $query = http_build_query([
            'location_id' => self::location_id(),
            'contact_id'  => (string) $contact_id,
            'pipeline_id' => (string) $pipeline_id,
            'limit'       => 100,
        ]);
        $res = self::request('GET', '/opportunities/search?' . $query);
        $list = [];
        if ($res['ok'] && isset($res['body']['opportunities']) && is_array($res['body']['opportunities'])) {
            foreach ($res['body']['opportunities'] as $o) {
                if (!is_array($o) || empty($o['id'])) {
                    continue;
                }
                // The search filters by pipeline; check again in case the filter is ignored
                if (!empty($o['pipelineId']) && (string) $o['pipelineId'] !== (string) $pipeline_id) {
                    continue;
                }
                $list[] = [
                    'id'              => (string) $o['id'],
                    'name'            => isset($o['name']) ? (string) $o['name'] : '',
                    'pipelineStageId' => isset($o['pipelineStageId']) ? (string) $o['pipelineStageId'] : '',
                    'status'          => isset($o['status']) ? (string) $o['status'] : '',
                    'monetaryValue'   => isset($o['monetaryValue']) ? (float) $o['monetaryValue'] : 0.0,
                ];
            }
        }
        $res['opportunities'] = $list;
        return $res;
    }

    /**
     * @param array $data pipelineId, pipelineStageId, status, name, monetaryValue, contactId
     * @return array result + 'opportunity_id'
     */
    public static function create_opportunity(array $data) {
        $data = array_merge(['locationId' => self::location_id(), 'status' => 'open'], $data);
        $res  = self::request('POST', '/opportunities/', $data);
        $res['opportunity_id'] = isset($res['body']['opportunity']['id']) ? (string) $res['body']['opportunity']['id'] : '';
        if ($res['ok'] && '' === $res['opportunity_id']) {
            $res['ok']    = false;
            $res['error'] = __('GoHighLevel did not return the opportunity ID.', 'gps-courses');
        }
        return $res;
    }

    /** @param array $data any of pipelineId, pipelineStageId, status, name, monetaryValue */
    public static function update_opportunity($opportunity_id, array $data) {
        return self::request('PUT', '/opportunities/' . rawurlencode((string) $opportunity_id), $data);
    }
}

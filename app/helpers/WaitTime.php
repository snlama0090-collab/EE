<?php
/**
 * Wait-time classification for chargers (Find Stations) - single source shared by
 * sections/find-stations.php (card list), api/stations.php (?id= charger list and
 * the driver-only ?wait_times=1 refresh).
 *
 * States per charger (mirrors the queue rules in api/bookings.php initiate_payment):
 *   free        - no booking in ('pending_payment','booked','charging')
 *   wait        - exactly one 'charging' booking and nobody waiting (seconds_left)
 *   full        - two active bookings, or one reserved (pending_payment/booked)
 *   unavailable - charger status maintenance/offline
 * Only aggregate counts are ever exposed - never other drivers' names,
 * battery percentages or booking IDs.
 */

function classify_charger_wait($charger_status, $active, $charging, $reserved, $seconds_left) {
    if ($charger_status === 'maintenance' || $charger_status === 'offline') {
        return ['state' => 'unavailable', 'seconds_left' => 0];
    }
    if ($active == 0) {
        return ['state' => 'free', 'seconds_left' => 0];
    }
    if ($active == 1 && $charging == 1 && $reserved == 0) {
        return ['state' => 'wait', 'seconds_left' => (int) max(0, $seconds_left)];
    }
    return ['state' => 'full', 'seconds_left' => 0];
}

/**
 * Human label. Estimates carry the "~" prefix by design. Returns null for
 * 'unavailable' so callers keep their own Maintenance/Offline labels.
 */
function wait_label($state, $seconds_left) {
    if ($state === 'free') return 'Free now';
    if ($state === 'wait') return 'Free in ~' . max(1, (int) ceil($seconds_left / 60)) . ' min';
    if ($state === 'full') return 'Queue full';
    return null;
}

/**
 * Raw per-charger wait rows for one station (or all stations). Seconds left are
 * computed in SQL (TIMESTAMPDIFF) and floored at 0.
 */
function charger_wait_rows($db, $station_id = null) {
    $sql = "SELECT c.station_id, c.id AS charger_id, c.status AS charger_status,
                   COUNT(b.id) AS active,
                   COALESCE(SUM(b.status = 'charging'), 0) AS charging,
                   COALESCE(SUM(b.status IN ('pending_payment','booked')), 0) AS reserved,
                   COALESCE(MAX(CASE WHEN b.status = 'charging'
                             THEN GREATEST(0, TIMESTAMPDIFF(SECOND, NOW(), b.session_ends_at)) END), 0) AS seconds_left
            FROM chargers c
            LEFT JOIN bookings b ON b.charger_id = c.id AND b.status IN ('pending_payment','booked','charging')";
    $params = [];
    if ($station_id !== null) {
        $sql .= " WHERE c.station_id = ?";
        $params[] = $station_id;
    }
    $sql .= " GROUP BY c.id";
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/** Per-charger states for one station: [charger_id => ['state','seconds_left','label']] */
function charger_wait_states($db, $station_id) {
    $out = [];
    foreach (charger_wait_rows($db, $station_id) as $r) {
        $w = classify_charger_wait($r['charger_status'], $r['active'], $r['charging'], $r['reserved'], $r['seconds_left']);
        $out[(int) $r['charger_id']] = $w + ['label' => wait_label($w['state'], $w['seconds_left'])];
    }
    return $out;
}

/**
 * Per-station best case across chargers (free > wait with the shortest seconds > full),
 * plus the available count (free + wait chargers - matches the booking rules).
 * Returns [station_id => ['state','seconds_left','label','available']].
 */
function station_wait_states($db, $station_id = null) {
    $byStation = [];
    foreach (charger_wait_rows($db, $station_id) as $r) {
        $w = classify_charger_wait($r['charger_status'], $r['active'], $r['charging'], $r['reserved'], $r['seconds_left']);
        $byStation[(int) $r['station_id']][] = $w;
    }
    $out = [];
    foreach ($byStation as $sid => $chargers) {
        $state = 'unavailable';
        $seconds = 0;
        $available = 0;
        foreach ($chargers as $w) {
            if ($w['state'] === 'free') {
                $available++;
                $state = 'free';
                $seconds = 0;
            } elseif ($w['state'] === 'wait') {
                $available++;
                if ($state !== 'free' && ($state !== 'wait' || $w['seconds_left'] < $seconds)) {
                    $state = 'wait';
                    $seconds = $w['seconds_left'];
                }
            } elseif ($w['state'] === 'full' && $state === 'unavailable') {
                $state = 'full';
            }
        }
        $out[$sid] = [
            'state' => $state,
            'seconds_left' => $seconds,
            'label' => wait_label($state, $seconds),
            'available' => $available,
        ];
    }
    return $out;
}
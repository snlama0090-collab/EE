// ===== SHARED HAVERSINE DISTANCE =====
// Single source of truth for "as the crow flies" distance between two
// lat/lng pairs (Earth radius = 6371 km). Used by landing.js and driver.php.
// Why Haversine: city-scale (Kathmandu Valley, <=15 km radius), cheap,
// dependency-free, ~0.5% accurate — more than enough for nearby-charger
// discovery. Alternatives rejected: Vincenty (overkill ellipsoid precision),
// spherical law of cosines (short-distance floating-point cancellation),
// routing/distance-matrix APIs (driving distance != straight-line, needs key +
// latency). SQL bounding box is used only as a pre-filter, never as the final
// distance.
function calculateDistance(lat1, lon1, lat2, lon2) {
    const R = 6371;
    const dLat = (lat2 - lat1) * Math.PI / 180;
    const dLon = (lon2 - lon1) * Math.PI / 180;
    const a = Math.sin(dLat / 2) * Math.sin(dLat / 2) +
              Math.cos(lat1 * Math.PI / 180) * Math.cos(lat2 * Math.PI / 180) *
              Math.sin(dLon / 2) * Math.sin(dLon / 2);
    return R * 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a));
}

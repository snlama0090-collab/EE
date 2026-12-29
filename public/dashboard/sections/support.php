<?php
require_once dirname(__DIR__, 3) . '/app/config/config.php';
require_once dirname(__DIR__, 3) . '/app/helpers/Auth.php';

Auth::requireUserType('driver');
$user_id = Auth::getCurrentUserId();
$db = getDB();

$stmt = $db->prepare("SELECT * FROM support_tickets WHERE user_type = 'driver' AND user_id = ? ORDER BY created_at DESC LIMIT 100");
$stmt->execute([$user_id]);
$tickets = $stmt->fetchAll();

// Quota hint - same rules api/support.php enforces server-side
$stmt = $db->prepare("SELECT COALESCE(SUM(status IN ('open','in_progress')),0) AS open_now,
                             COALESCE(SUM(created_at >= NOW() - INTERVAL 24 HOUR),0) AS recent
                      FROM support_tickets WHERE user_type = 'driver' AND user_id = ?");
$stmt->execute([$user_id]);
$quota = $stmt->fetch();
$openCount   = (int) $quota['open_now'];
$recentCount = (int) $quota['recent'];
$atLimit     = $openCount >= SUPPORT_MAX_OPEN_TICKETS || $recentCount >= SUPPORT_MAX_TICKETS_PER_DAY;

$badgeClass = function ($s) {
    return ['open' => 'badge-warning', 'in_progress' => 'badge-info', 'resolved' => 'badge-success'][$s] ?? 'badge-secondary';
};
?>
<div class="listing-header">
    <div class="listing-title">
        <h1>Help & Support</h1>
        <p>Get help with your charging experience</p>
    </div>
</div>

<div class="breadcrumb">
    <a href="#" onclick="loadSection('dashboard'); return false;">Dashboard</a>
    <i class="fas fa-chevron-right"></i>
    <span class="current">Support</span>
</div>

<div class="card" style="padding:24px;margin-top:20px;">
    <h3 style="margin-bottom:16px;"><i class="fas fa-life-ring" style="color:#007AFF;"></i> Submit a Ticket</h3>
    <p style="font-size:12px;color:var(--gray);margin:0 0 14px;">Limits: <?php echo $openCount; ?>/<?php echo SUPPORT_MAX_OPEN_TICKETS; ?> open tickets &middot; <?php echo $recentCount; ?>/<?php echo SUPPORT_MAX_TICKETS_PER_DAY; ?> submitted in the last 24 hours.</p>
    <div class="form-group" style="margin-bottom:14px;">
        <label style="display:block;font-size:13px;font-weight:600;margin-bottom:6px;">Category</label>
        <select id="st-category" style="width:100%;padding:10px 12px;border:1px solid var(--input);border-radius:var(--radius);font-size:14px;background:var(--card);color:var(--foreground);">
            <option value="general">General question</option>
            <option value="booking">Booking issue</option>
            <option value="billing">Payment / billing</option>
            <option value="charger">Charger problem</option>
            <option value="account">Account issue</option>
            <option value="other">Other</option>
        </select>
    </div>
    <div class="form-group" style="margin-bottom:14px;">
        <label style="display:block;font-size:13px;font-weight:600;margin-bottom:6px;">Subject</label>
        <input type="text" id="st-subject" maxlength="150" placeholder="Short summary" style="width:100%;padding:10px 12px;border:1px solid var(--input);border-radius:var(--radius);font-size:14px;background:var(--card);color:var(--foreground);">
    </div>
    <div class="form-group" style="margin-bottom:14px;">
        <label style="display:block;font-size:13px;font-weight:600;margin-bottom:6px;">Message</label>
        <textarea id="st-message" maxlength="5000" rows="5" placeholder="Describe the problem…" style="width:100%;padding:10px 12px;border:1px solid var(--input);border-radius:var(--radius);font-size:14px;background:var(--card);color:var(--foreground);resize:none;"></textarea>
    </div>
    <button type="button" class="btn btn-primary" id="st-submit"<?php if ($atLimit) echo ' disabled title="Ticket limit reached - see limits above"'; ?>>Send Ticket</button>
    <span id="st-feedback" style="margin-left:12px;font-size:13px;"></span>
</div>

<div class="card" style="padding:24px;">
    <h3 style="margin-bottom:16px;"><i class="fas fa-inbox"></i> My Tickets</h3>
    <?php if (!$tickets): ?>
        <p style="color:var(--gray);font-size:13px;">No tickets yet — submit one above and our team will respond here.</p>
    <?php else: foreach ($tickets as $t):
        $bc = $badgeClass($t['status']); ?>
        <div style="border:1px solid var(--input);border-radius:var(--radius);padding:14px;margin-bottom:12px;">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;">
                <strong style="font-size:14px;"><?php echo htmlspecialchars($t['subject']); ?></strong>
                <span class="badge <?php echo $bc; ?>"><?php echo htmlspecialchars($t['status']); ?></span>
            </div>
            <div style="color:var(--gray);font-size:12px;margin-bottom:6px;">
                <?php echo htmlspecialchars($t['created_at']); ?> · <?php echo htmlspecialchars($t['category']); ?>
            </div>
            <p style="font-size:13px;white-space:pre-wrap;"><?php echo htmlspecialchars($t['message']); ?></p>
            <?php if ($t['admin_reply'] !== null): ?>
                <div style="background:rgba(9, 9, 11, 0.08);border-left:3px solid var(--primary);padding:10px 12px;margin-top:10px;border-radius:4px;">
                    <div style="font-size:12px;font-weight:700;color:#007AFF;margin-bottom:4px;"><i class="fas fa-headset"></i> Support Team · <?php echo htmlspecialchars($t['replied_at']); ?></div>
                    <p style="font-size:13px;white-space:pre-wrap;"><?php echo htmlspecialchars($t['admin_reply']); ?></p>
                </div>
            <?php endif; ?>
        </div>
    <?php endforeach; endif; ?>
</div>

<script>
(function () {
    var btn = document.getElementById('st-submit');
    if (!btn) return;
    btn.addEventListener('click', function () {
        var subject = document.getElementById('st-subject').value.trim();
        var message = document.getElementById('st-message').value.trim();
        if (!subject) { showToast('Please enter a subject.', 'error'); return; }
        if (!message) { showToast('Please describe your issue in the message.', 'error'); return; }
        var payload = {
            action: 'create',
            user_type: 'driver',
            category: document.getElementById('st-category').value,
            subject: subject,
            message: message
        };
        btn.disabled = true; // in-flight guard: no duplicate submits
        fetch('/EE/api/support.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload) })
            .then(function (r) {
                return r.json().catch(function () {
                    return { status: 'error', message: 'Unexpected server response (HTTP ' + r.status + '). Refresh the page and try again.' };
                });
            })
            .then(function (res) {
                btn.disabled = false;
                if (res.status === 'success') {
                    showToast('Ticket submitted! We will reply here.', 'success');
                    loadSection('support', true);
                } else {
                    showToast(res.message || 'Failed to submit ticket.', 'error');
                }
            })
            .catch(function () { btn.disabled = false; showToast('Network error. Please try again.', 'error'); });
    });
})();
</script>

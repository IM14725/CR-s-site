<?php
declare(strict_types=1);
require_once 'include/auth.php';
require_once 'include/venues.php';
$user = require_any_user();          // CRs, Ministry and Admin can all use this page

const REASONS = ['Class cancelled', 'Lecturer absent', 'Class rescheduled', 'Venue not in use'];
const TIME_PATTERN = '/^([01]\d|2[0-3]):[0-5]\d$/';
const DAYS_AHEAD = 6;        // the week strip: today plus the next 6 days...
const CLOSED_WEEKDAY = 0;    // ...without Sunday (date('w') = 0), so it shows 6 days
const KEEP_DAYS_AFTER = 2;   // a report is deleted 2 days after its day has passed

// Dates come from PHP (Africa/Dar_es_Salaam), not MySQL, so both always agree on "today".
$today = date('Y-m-d');
$now   = date('H:i');
$week  = [];
for ($i = 0; $i <= DAYS_AHEAD; $i++) {
    $date = strtotime("$today +$i day");
    if ((int)date('w', $date) !== CLOSED_WEEKDAY) {
        $week[] = date('Y-m-d', $date);
    }
}
$lastDay = end($week);

/** The requested day if it is in this week, otherwise today. */
function pick_day(mixed $value, array $week): string
{
    return is_string($value) && in_array($value, $week, true) ? $value : $week[0];
}

/** "Today", "Tomorrow" or "Wed 23 Dec". */
function day_label(string $date, string $today): string
{
    $diff = (int)round((strtotime($date) - strtotime($today)) / 86400);
    return match ($diff) {
        0       => 'Today',
        1       => 'Tomorrow',
        default => date('D j M', strtotime($date)),
    };
}

/** "today", "tomorrow" or "on Wed 23 Dec", for sentences. */
function day_phrase(string $date, string $today): string
{
    $label = day_label($date, $today);
    return in_array($label, ['Today', 'Tomorrow'], true) ? strtolower($label) : "on $label";
}

/** Go back to the board on the given day (Post/Redirect/Get). */
function back_to(string $day): never
{
    header('Location: index.php?day=' . urlencode($day));
    exit;
}

// Clean up: reports whose day passed more than KEEP_DAYS_AFTER days ago (bookings go with them).
db()->prepare('DELETE FROM reports WHERE report_date < ?')
    ->execute([date('Y-m-d', strtotime("$today -" . KEEP_DAYS_AFTER . ' day'))]);

// The day being viewed. Forms post back to this same URL, so actions keep it too.
$day = pick_day($_GET['day'] ?? null, $week);

$me = $user['id'];
$errors = [];
$old = ['venue' => '', 'reportDate' => $day, 'startTime' => '', 'endTime' => '', 'reason' => REASONS[0]];
$showForm = false;

// ---------- Handle POST actions ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    // ----- Report a free venue -----
    if ($action === 'report') {
        $old = [
            'venue'      => preg_replace('/\s+/', ' ', trim((string)($_POST['venue'] ?? ''))),
            'reportDate' => (string)($_POST['report_date'] ?? ''),
            'startTime'  => (string)($_POST['startTime'] ?? ''),
            'endTime'   => (string)($_POST['endTime'] ?? ''),
            'reason'    => (string)($_POST['reason'] ?? ''),
        ];

        if (!is_official_venue($old['venue'])) {
            $errors[] = 'Choose a venue from the list. Start typing, e.g. "B 15" or "Auto Lab".';
        }
        $validDay = in_array($old['reportDate'], $week, true);
        if (!$validDay) {
            $errors[] = 'Choose one of the days shown. Sundays are not available.';
        }
        $validTimes = preg_match(TIME_PATTERN, $old['startTime']) && preg_match(TIME_PATTERN, $old['endTime']);
        if (!$validTimes) {
            $errors[] = 'Enter a valid start and end time.';
        } elseif ($old['endTime'] <= $old['startTime']) {
            $errors[] = 'End time must be after start time.';
        } elseif ($old['reportDate'] === $today && $old['endTime'] <= $now) {
            $errors[] = 'This time slot has already ended today.';
        }
        if (!in_array($old['reason'], REASONS, true)) {
            $errors[] = 'Choose a valid reason.';
        }

        if (!$errors) {
            db()->prepare('INSERT INTO reports (cr_id, venue, report_date, start_time, end_time, reason) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([$me, $old['venue'], $old['reportDate'], $old['startTime'], $old['endTime'], $old['reason']]);
            $_SESSION['flash'] = ['type' => 'success', 'text' => "{$old['venue']} reported as free " . day_phrase($old['reportDate'], $today) . '.'];
            back_to($old['reportDate']);
        }
        if (!$validDay) {
            $old['reportDate'] = $day;
        }
        $showForm = true;
    }

    // ----- Book a venue -----
    if ($action === 'book') {
        $reportId = (string)($_POST['report_id'] ?? '');

        // Only reports in this week's strip whose time hasn't ended can be booked.
        $stmt = db()->prepare('SELECT venue, report_date FROM reports
                               WHERE id = ? AND report_date BETWEEN ? AND ?
                                 AND (report_date > ? OR end_time > ?)');
        $stmt->execute([$reportId, $today, $lastDay, $today, $now]);
        $report = $stmt->fetch();
        if ($report !== false && !in_array($report['report_date'], $week, true)) {
            $report = false;   // a Sunday report made before Sundays were removed
        }
        $venue = $report['venue'] ?? null;

        if ($report === false) {
            $_SESSION['flash'] = ['type' => 'error', 'text' => 'That venue is no longer available.'];
        } else {
            try {
                db()->prepare('INSERT INTO bookings (cr_id, report_id) VALUES (?, ?)')->execute([$me, $reportId]);
                $_SESSION['flash'] = ['type' => 'success', 'text' => "You booked $venue " . day_phrase($report['report_date'], $today) . '.'];
            } catch (PDOException $e) {
                // UNIQUE(report_id): someone else booked it first.
                if (($e->errorInfo[1] ?? null) !== 1062) {
                    throw $e;
                }
                $_SESSION['flash'] = ['type' => 'error', 'text' => "Sorry, $venue was just booked by another CR."];
            }
        }
        back_to($day);
    }

    // ----- Cancel my booking -----
    if ($action === 'cancel_booking') {
        $stmt = db()->prepare('DELETE FROM bookings WHERE report_id = ? AND cr_id = ?');
        $stmt->execute([(string)($_POST['report_id'] ?? ''), $me]);
        $_SESSION['flash'] = $stmt->rowCount() === 1
            ? ['type' => 'success', 'text' => 'Booking cancelled. The venue is available again.']
            : ['type' => 'error',   'text' => 'Booking not found.'];
        back_to($day);
    }

    // ----- Remove my own report -----
    if ($action === 'delete_report') {
        $stmt = db()->prepare('DELETE FROM reports WHERE id = ? AND cr_id = ?');
        $stmt->execute([(string)($_POST['report_id'] ?? ''), $me]);
        $_SESSION['flash'] = $stmt->rowCount() === 1
            ? ['type' => 'success', 'text' => 'Report removed.']
            : ['type' => 'error',   'text' => 'Report not found.'];
        back_to($day);
    }
}

// ---------- Read data for the page ----------
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

// Free venues per day for the week strip (not booked, time not over).
$stmt = db()->prepare('
    SELECT r.report_date, COUNT(*) AS free
    FROM reports r
    LEFT JOIN bookings b ON b.report_id = r.id
    WHERE r.report_date BETWEEN ? AND ? AND (r.report_date > ? OR r.end_time > ?) AND b.id IS NULL
    GROUP BY r.report_date
');
$stmt->execute([$today, $lastDay, $today, $now]);
$freeCount = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

// The chosen day's venues that haven't ended, with who booked them (if anyone).
$stmt = db()->prepare('
    SELECT r.id, r.cr_id, r.venue, r.start_time, r.end_time, r.reason,
           reporter.full_name AS reported_by,
           b.cr_id            AS booked_by_id,
           booker.full_name   AS booked_by,
           booker.role        AS booker_role,
           booker.level       AS booker_level,
           booker.stream      AS booker_stream
    FROM reports r
    JOIN users reporter      ON reporter.id = r.cr_id
    LEFT JOIN bookings b     ON b.report_id = r.id
    LEFT JOIN users booker   ON booker.id = b.cr_id
    WHERE r.report_date = ? AND (r.report_date > ? OR r.end_time > ?)
    ORDER BY (b.id IS NOT NULL), r.start_time
');
$stmt->execute([$day, $today, $now]);
$venues = $stmt->fetchAll();

/** "Level 8, stream A" for CRs/Ministry, or "Admin" for accounts without a level. */
function member_info(?string $role, ?string $level, ?string $stream): string
{
    if ($level === null) {
        return ROLE_LABELS[$role] ?? '';
    }
    return ucfirst($level) . ', stream ' . $stream;
}

function show_time(string $time): string
{
    return date('g:i a', strtotime($time));   // "14:30:00" -> "2:30 pm"
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>NIT Venue Report</title>
    <link rel="stylesheet" href="assets/style.css?v=<?= filemtime(__DIR__ . '/assets/style.css') ?>">
    <link rel="stylesheet" href="assets/responsive.css?v=<?= filemtime(__DIR__ . '/assets/responsive.css') ?>">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/7.3.1/css/all.min.css" />
</head>
<body class="venuePage">
    <header>
        <div class="profile">
            <img src="assets/image/nit.jpeg" alt="NIT logo">
        </div>
        <h1>NIT Venue Report System</h1>
        <nav class="topNav">
            <?php if ($user['role'] !== 'cr'): ?>
                <a href="admin.php" class="actionBtn"><i class="fa-solid fa-user-gear"></i> <?= e(ROLE_LABELS[$user['role']]) ?> Panel</a>
            <?php endif; ?>
            <form method="post" action="logout.php" class="logoutForm">
                <?= csrf_field() ?>
                <button type="submit" class="actionBtn"><i class="fa-solid fa-right-from-bracket"></i> Logout</button>
            </form>
        </nav>
    </header>

    <section class="container">
        <div class="innerContainer">
            <div class="welcome">
                <h2>Welcome, <?= e(explode(' ', $user['full_name'])[0]) ?>!</h2>
                <p>Publish &amp; Book available free venue.</p>
            </div>

            <div class="infContainer">
                <div class="info">
                    <p><?= e($user['reg_number'] ?? $user['username']) ?></p>
                    <p><?= e($user['full_name']) ?></p>
                </div>
                <div class="info">
                    <p><?= e(ROLE_LABELS[$user['role']]) ?></p>
                    <p><?= e(member_info($user['role'], $user['level'], $user['stream'])) ?></p>
                </div>
            </div>
        </div>
        <button type="button" class="reportBtn">
            <i class="fa-solid fa-circle-plus"></i>
            <span>Report Free Venue</span>
        </button>
    </section>

    <?php if ($flash): ?>
        <p class="alert alert-<?= e($flash['type']) ?>" role="alert"><?= e($flash['text']) ?></p>
    <?php endif; ?>

    <section class="container venueBoard">
        <div class="upperContainer">
            <h2>Available Venue</h2>

            <nav class="weekStrip" aria-label="Choose a day">
                <?php foreach ($week as $d): ?>
                    <?php $free = (int)($freeCount[$d] ?? 0); ?>
                    <a href="?day=<?= e($d) ?>" class="dayTab <?= $d === $day ? 'active' : '' ?>"
                       <?= $d === $day ? 'aria-current="date"' : '' ?>
                       title="<?= e(date('l j F', strtotime($d))) ?>: <?= $free ?> free">
                        <small><?= e($d === $today ? 'Today' : date('D', strtotime($d))) ?></small>
                        <strong><?= e(date('j', strtotime($d))) ?></strong>
                        <small class="freeCount <?= $free ? 'hasFree' : '' ?>"><?= $free ?> free</small>
                    </a>
                <?php endforeach; ?>
            </nav>
            <p class="dayHeading"><?= e(date('l, j F Y', strtotime($day))) ?></p>

            <?php if (!$venues): ?>
                <h2 class="notFound"><i class="fa-regular fa-face-sad-tear"></i></h2>
                <h2 class="notFound">No free venues reported <?= e(day_phrase($day, $today)) ?>.</h2>
            <?php endif; ?>

            <?php foreach ($venues as $v): ?>
                <?php $booked = $v['booked_by_id'] !== null; ?>
                <div class="venueContainer <?= $booked ? 'booked' : '' ?>" data-report-id="<?= e($v['id']) ?>"
                     data-day="<?= e(day_label($day, $today)) ?>">
                    <p><span>Venue: </span><span class="venue"><?= e($v['venue']) ?></span></p>
                    <p><span>Status: </span>
                        <span class="status">
                            <?php if (!$booked): ?>
                                Available
                            <?php elseif ($v['booked_by_id'] === $me): ?>
                                Booked by you
                            <?php else: ?>
                                Booked by <?= e($v['booked_by']) ?> (<?= e(member_info($v['booker_role'], $v['booker_level'], $v['booker_stream'])) ?>)
                            <?php endif; ?>
                        </span>
                    </p>
                    <p><small>Reason: <?= e($v['reason']) ?> · Reported by <?= e($v['cr_id'] === $me ? 'you' : $v['reported_by']) ?></small></p>

                    <div class="timeContainer">
                        <div class="time">
                            <p class="icon"><i class="fa-solid fa-hourglass-start"></i></p>
                            <div class="timeInfo">
                                <p><small>Free from:</small></p>
                                <p><small><?= e(show_time($v['start_time'])) ?></small></p>
                            </div>
                        </div>

                        <div class="time">
                            <p class="icon"><i class="fa-solid fa-hourglass-end"></i></p>
                            <div class="timeInfo">
                                <p><small>Until:</small></p>
                                <p><small><?= e(show_time($v['end_time'])) ?></small></p>
                            </div>
                        </div>

                        <?php if (!$booked): ?>
                            <button type="button" class="bookBtn bookNow"><i class="fa-solid fa-bookmark"></i> Book Now</button>
                        <?php elseif ($v['booked_by_id'] === $me): ?>
                            <form method="post" onsubmit="return confirm('Cancel your booking?');">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="cancel_booking">
                                <input type="hidden" name="report_id" value="<?= e($v['id']) ?>">
                                <button type="submit" class="bookBtn"><i class="fa-solid fa-xmark"></i> Cancel Booking</button>
                            </form>
                        <?php else: ?>
                            <button type="button" class="bookBtn" disabled><i class="fa-solid fa-lock"></i> Booked</button>
                        <?php endif; ?>
                    </div>

                    <?php if ($v['cr_id'] === $me): ?>
                        <form method="post" onsubmit="return confirm('Remove this report? Any booking on it will be removed too.');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="delete_report">
                            <input type="hidden" name="report_id" value="<?= e($v['id']) ?>">
                            <button type="submit" class="actionBtn delete"><i class="fa-solid fa-trash"></i> Remove my report</button>
                        </form>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    </section>

    <!-- Report form overlay -->
    <section class="bookFormContainer <?= $showForm ? '' : 'displayNone' ?>">
        <div class="close">
            <button type="button" class="closeBtn"><i class="fa-solid fa-x"></i></button>
        </div>
        <h3>Report Free Venue</h3>
        <form method="post" class="formContainer">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="report">

            <?php foreach ($errors as $error): ?>
                <p class="alert alert-error" role="alert"><?= e($error) ?></p>
            <?php endforeach; ?>

            <div class="formInput venueSearch">
                <label for="venue">Venue Name: </label>
                <input type="text" name="venue" placeholder="Search e.g. B 15, LR 01, Auto Lab" id="venue" class="inputText"
                       value="<?= e($old['venue']) ?>" maxlength="50" autocomplete="off" required
                       role="combobox" aria-autocomplete="list" aria-controls="venueSuggestions" aria-expanded="false">
                <ul id="venueSuggestions" class="venueSuggestions" role="listbox" hidden></ul>
            </div>

            <fieldset class="formInput">
                <legend>Day:</legend>
                <div class="weekStrip pickDay">
                    <?php foreach ($week as $d): ?>
                        <label class="dayTab" title="<?= e(date('l j F', strtotime($d))) ?>">
                            <input type="radio" name="report_date" value="<?= e($d) ?>" required
                                   <?= $old['reportDate'] === $d ? 'checked' : '' ?>>
                            <small><?= e($d === $today ? 'Today' : date('D', strtotime($d))) ?></small>
                            <strong><?= e(date('j', strtotime($d))) ?></strong>
                            <small><?= e(date('M', strtotime($d))) ?></small>
                        </label>
                    <?php endforeach; ?>
                </div>
            </fieldset>

            <div class="setTimeContainer">
                <div class="setTime">
                    <label for="startTime">Start Time: </label>
                    <input type="time" class="inputText" name="startTime" id="startTime" value="<?= e($old['startTime']) ?>" required>
                </div>
                <div class="setTime">
                    <label for="endTime">End Time: </label>
                    <input type="time" class="inputText" name="endTime" id="endTime" value="<?= e($old['endTime']) ?>" required>
                </div>
            </div>

            <div class="formInput">
                <label for="reason">Reason: </label>
                <select name="reason" id="reason" class="inputText">
                    <?php foreach (REASONS as $r): ?>
                        <option value="<?= e($r) ?>" <?= $old['reason'] === $r ? 'selected' : '' ?>><?= e($r) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="reportBtnContainer">
                <input type="submit" value="Report" class="reportBtn">
            </div>
        </form>
    </section>

    <!-- Booking confirmation overlay -->
    <section class="confirmContainer displayNone">
        <div class="close">
            <button type="button" class="closeBtn"><i class="fa-solid fa-x"></i></button>
        </div>
        <h3>Venue Confirmation</h3>
        <form method="post" class="formContainer">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="book">
            <input type="hidden" name="report_id" id="confirmReportId">
            <div class="formInput">
                <label for="confirm">Venue: </label>
                <input type="text" id="confirm" class="inputText" readonly>
            </div>
            <div class="confirmBtnContainer">
                <input type="button" value="Cancel" class="reportBtn cancel">
                <input type="submit" value="Confirm" class="reportBtn confirm">
            </div>
        </form>
    </section>

    <footer>
        <p><small>&copy; <span id="currentYear"></span> all right reserved</small></p>
    </footer>
    <script src="assets/main.js?v=<?= filemtime(__DIR__ . '/assets/main.js') ?>"></script>
</body>
</html>

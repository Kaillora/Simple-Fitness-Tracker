<?php
session_start();
require_once __DIR__ . '/config.php';

$pdo = get_db();

function set_flash(string $type, string $message): void
{
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

function current_user(): ?array
{
    return $_SESSION['user'] ?? null;
}

function ensure_logged_in(): void
{
    if (!current_user()) {
        set_flash('error', 'Please log in first.');
        header('Location: index.php');
        exit;
    }
}

function fetch_latest_workouts(PDO $pdo, int $userId): array
{
    $stmt = $pdo->prepare(
        'SELECT w.id, w.workout_date, w.notes, e.name AS exercise_name, d.sets, d.reps, d.weight
         FROM workouts w
         JOIN workout_details d ON d.workout_id = w.id
         JOIN exercises e ON e.id = d.exercise_id
         WHERE w.user_id = ?
         ORDER BY w.workout_date DESC, w.id DESC
         LIMIT 25'
    );
    $stmt->execute([$userId]);

    $grouped = [];
    foreach ($stmt as $row) {
        $wid = $row['id'];
        if (!isset($grouped[$wid])) {
            $grouped[$wid] = [
                'workout_date' => $row['workout_date'],
                'notes' => $row['notes'],
                'details' => [],
            ];
        }
        $grouped[$wid]['details'][] = [
            'exercise_name' => $row['exercise_name'],
            'sets' => $row['sets'],
            'reps' => $row['reps'],
            'weight' => $row['weight'],
        ];
    }

    return array_slice(array_values($grouped), 0, 5);
}

function fetch_progress(PDO $pdo, int $userId): array
{
    $stmt = $pdo->prepare(
        'SELECT record_date, body_weight, notes
         FROM progress_records
         WHERE user_id = ?
         ORDER BY record_date DESC
         LIMIT 5'
    );
    $stmt->execute([$userId]);
    return $stmt->fetchAll();
}

function fetch_goals(PDO $pdo, int $userId): array
{
    $stmt = $pdo->prepare(
        'SELECT id, description, target_metric, target_date, achieved
         FROM goals
         WHERE user_id = ?
         ORDER BY achieved ASC, target_date ASC
         LIMIT 5'
    );
    $stmt->execute([$userId]);
    return $stmt->fetchAll();
}

function fetch_exercises(PDO $pdo): array
{
    return $pdo->query('SELECT id, name FROM exercises ORDER BY name')->fetchAll();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    try {
        switch ($action) {
            case 'register':
                $name = trim($_POST['name'] ?? '');
                $email = trim($_POST['email'] ?? '');
                $password = $_POST['password'] ?? '';

                if ($name === '' || $email === '' || $password === '') {
                    throw new RuntimeException('All fields are required.');
                }

                $hash = password_hash($password, PASSWORD_DEFAULT);
                $stmt = $pdo->prepare('INSERT INTO users (name, email, password_hash) VALUES (?, ?, ?)');
                $stmt->execute([$name, $email, $hash]);

                set_flash('success', 'Account created! Please log in.');
                break;

            case 'login':
                $email = trim($_POST['email'] ?? '');
                $password = $_POST['password'] ?? '';

                $stmt = $pdo->prepare('SELECT * FROM users WHERE email = ?');
                $stmt->execute([$email]);
                $user = $stmt->fetch();

                if (!$user || !password_verify($password, $user['password_hash'])) {
                    throw new RuntimeException('Invalid email/password.');
                }

                $_SESSION['user'] = [
                    'id' => $user['id'],
                    'name' => $user['name'],
                    'email' => $user['email'],
                ];
                set_flash('success', 'Welcome back!');
                break;

            case 'logout':
                session_destroy();
                session_start();
                set_flash('success', 'Logged out.');
                break;

            case 'add_exercise':
                ensure_logged_in();
                $name = trim($_POST['exercise_name'] ?? '');
                $group = trim($_POST['muscle_group'] ?? '');
                if ($name === '') {
                    throw new RuntimeException('Exercise name required.');
                }
                $stmt = $pdo->prepare('INSERT INTO exercises (name, muscle_group) VALUES (?, ?) ON DUPLICATE KEY UPDATE muscle_group = VALUES(muscle_group)');
                $stmt->execute([$name, $group ?: null]);
                set_flash('success', 'Exercise saved.');
                break;

            case 'log_workout':
                ensure_logged_in();
                $userId = current_user()['id'];
                $date = $_POST['workout_date'] ?? '';
                $notes = trim($_POST['notes'] ?? '');
                $exerciseId = $_POST['exercise_id'] ?? '';
                $sets = (int)($_POST['sets'] ?? 0);
                $reps = (int)($_POST['reps'] ?? 0);
                $weight = $_POST['weight'] !== '' ? (float)$_POST['weight'] : null;

                if ($date === '' || $exerciseId === '' || $sets <= 0 || $reps <= 0) {
                    throw new RuntimeException('Date, exercise, sets, and reps are required.');
                }

                $pdo->beginTransaction();
                $stmt = $pdo->prepare('INSERT INTO workouts (user_id, workout_date, notes) VALUES (?, ?, ?)');
                $stmt->execute([$userId, $date, $notes ?: null]);
                $workoutId = (int)$pdo->lastInsertId();

                $stmt = $pdo->prepare('INSERT INTO workout_details (workout_id, exercise_id, sets, reps, weight) VALUES (?, ?, ?, ?, ?)');
                $stmt->execute([$workoutId, $exerciseId, $sets, $reps, $weight]);
                $pdo->commit();

                set_flash('success', 'Workout logged.');
                break;

            case 'add_progress':
                ensure_logged_in();
                $userId = current_user()['id'];
                $date = $_POST['record_date'] ?? '';
                if ($date === '') {
                    throw new RuntimeException('Record date required.');
                }
                $weight = $_POST['body_weight'] !== '' ? (float)$_POST['body_weight'] : null;
                $notes = trim($_POST['progress_notes'] ?? '');
                $stmt = $pdo->prepare('INSERT INTO progress_records (user_id, record_date, body_weight, notes) VALUES (?, ?, ?, ?)');
                $stmt->execute([$userId, $date, $weight, $notes ?: null]);
                set_flash('success', 'Progress recorded.');
                break;

            case 'add_goal':
                ensure_logged_in();
                $userId = current_user()['id'];
                $description = trim($_POST['description'] ?? '');
                $metric = trim($_POST['target_metric'] ?? '');
                $date = $_POST['target_date'] ?? '';
                if ($description === '' || $date === '') {
                    throw new RuntimeException('Description and target date required.');
                }
                $stmt = $pdo->prepare('INSERT INTO goals (user_id, description, target_metric, target_date) VALUES (?, ?, ?, ?)');
                $stmt->execute([$userId, $description, $metric ?: null, $date]);
                set_flash('success', 'Goal added.');
                break;

            case 'complete_goal':
                ensure_logged_in();
                $userId = current_user()['id'];
                $goalId = (int)($_POST['goal_id'] ?? 0);
                if ($goalId <= 0) {
                    throw new RuntimeException('Goal not found.');
                }
                $stmt = $pdo->prepare('UPDATE goals SET achieved = 1 WHERE id = ? AND user_id = ?');
                $stmt->execute([$goalId, $userId]);
                set_flash('success', 'Goal marked as complete.');
                break;

            default:
                set_flash('error', 'Unknown action.');
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        set_flash('error', $e->getMessage());
    }

    header('Location: index.php');
    exit;
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$user = current_user();
$workouts = $user ? fetch_latest_workouts($pdo, $user['id']) : [];
$progress = $user ? fetch_progress($pdo, $user['id']) : [];
$goals = $user ? fetch_goals($pdo, $user['id']) : [];
$exercises = fetch_exercises($pdo);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Fitness Tracker</title>
    <link rel="stylesheet" href="style.css">
</head>
<body>
    <div class="layout">
        <header>
            <h1>Fitness Tracker</h1>
            <p>Log workouts, track progress, and smash your goals.</p>
            <?php if ($user): ?>
                <p>Logged in as <?= htmlspecialchars($user['name']) ?></p>
            <?php endif; ?>
        </header>

        <?php if ($flash): ?>
            <div class="flash <?= htmlspecialchars($flash['type']) ?>">
                <?= htmlspecialchars($flash['message']) ?>
            </div>
        <?php endif; ?>

        <?php if (!$user): ?>
            <section class="grid grid-2">
                <div>
                    <h2>Create Account</h2>
                    <form method="post">
                        <input type="hidden" name="action" value="register">
                        <label>Name
                            <input type="text" name="name" required>
                        </label>
                        <label>Email
                            <input type="email" name="email" required>
                        </label>
                        <label>Password
                            <input type="password" name="password" required>
                        </label>
                        <button type="submit">Sign Up</button>
                    </form>
                </div>
                <div>
                    <h2>Log In</h2>
                    <form method="post">
                        <input type="hidden" name="action" value="login">
                        <label>Email
                            <input type="email" name="email" required>
                        </label>
                        <label>Password
                            <input type="password" name="password" required>
                        </label>
                        <button type="submit">Log In</button>
                    </form>
                </div>
            </section>
        <?php else: ?>
            <section>
                <form method="post" style="text-align:right">
                    <input type="hidden" name="action" value="logout">
                    <button type="submit">Log Out</button>
                </form>
                <div class="grid grid-2">
                    <div>
                        <h2>Log Workout</h2>
                        <form method="post">
                            <input type="hidden" name="action" value="log_workout">
                            <label>Date
                                <input type="date" name="workout_date" required>
                            </label>
                            <label>Exercise
                                <select name="exercise_id" required>
                                    <option value="">Select exercise</option>
                                    <?php foreach ($exercises as $exercise): ?>
                                        <option value="<?= $exercise['id'] ?>"><?= htmlspecialchars($exercise['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <label>Sets
                                <input type="number" name="sets" min="1" required>
                            </label>
                            <label>Reps
                                <input type="number" name="reps" min="1" required>
                            </label>
                            <label>Weight (lbs)
                                <input type="number" name="weight" step="0.1" min="0">
                            </label>
                            <label>Notes
                                <textarea name="notes" rows="2"></textarea>
                            </label>
                            <button type="submit">Save Workout</button>
                        </form>
                    </div>
                    <div>
                        <h2>Record Progress</h2>
                        <form method="post">
                            <input type="hidden" name="action" value="add_progress">
                            <label>Date
                                <input type="date" name="record_date" required>
                            </label>
                            <label>Body Weight (lbs)
                                <input type="number" name="body_weight" step="0.1" min="0">
                            </label>
                            <label>Notes
                                <textarea name="progress_notes" rows="2"></textarea>
                            </label>
                            <button type="submit">Save Progress</button>
                        </form>
                    </div>
                </div>
            </section>

            <section>
                <h2>Goals</h2>
                <form method="post" class="grid grid-2">
                    <input type="hidden" name="action" value="add_goal">
                    <label>Description
                        <input type="text" name="description" required>
                    </label>
                    <label>Target Metric
                        <input type="text" name="target_metric" placeholder="e.g. Bench 150 lbs">
                    </label>
                    <label>Target Date
                        <input type="date" name="target_date" required>
                    </label>
                    <div style="align-self:end">
                        <button type="submit">Add Goal</button>
                    </div>
                </form>

                <table>
                    <thead>
                        <tr>
                            <th>Description</th>
                            <th>Metric</th>
                            <th>Target Date</th>
                            <th>Status</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!$goals): ?>
                            <tr><td colspan="5">No goals yet.</td></tr>
                        <?php endif; ?>
                        <?php foreach ($goals as $goal): ?>
                            <tr>
                                <td><?= htmlspecialchars($goal['description']) ?></td>
                                <td><?= htmlspecialchars($goal['target_metric'] ?? '-') ?></td>
                                <td><?= htmlspecialchars($goal['target_date']) ?></td>
                                <td><?= $goal['achieved'] ? 'Complete' : 'Active' ?></td>
                                <td>
                                    <?php if (!$goal['achieved']): ?>
                                        <form method="post">
                                            <input type="hidden" name="action" value="complete_goal">
                                            <input type="hidden" name="goal_id" value="<?= $goal['id'] ?>">
                                            <button type="submit">Mark Done</button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </section>

            <section class="grid grid-2">
                <div>
                    <h2>Recent Workouts</h2>
                    <?php if (!$workouts): ?>
                        <p>No workouts logged yet.</p>
                    <?php else: ?>
                        <?php foreach ($workouts as $workout): ?>
                            <div style="margin-bottom:1rem">
                                <strong><?= htmlspecialchars($workout['workout_date']) ?></strong>
                                <?php if ($workout['notes']): ?>
                                    <p><?= htmlspecialchars($workout['notes']) ?></p>
                                <?php endif; ?>
                                <table>
                                    <thead>
                                        <tr>
                                            <th>Exercise</th>
                                            <th>Sets</th>
                                            <th>Reps</th>
                                            <th>Weight</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($workout['details'] as $detail): ?>
                                            <tr>
                                                <td><?= htmlspecialchars($detail['exercise_name']) ?></td>
                                                <td><?= (int)$detail['sets'] ?></td>
                                                <td><?= (int)$detail['reps'] ?></td>
                                                <td><?= $detail['weight'] !== null ? htmlspecialchars($detail['weight']) : '-' ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
                <div>
                    <h2>Progress Log</h2>
                    <table>
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>Body Weight</th>
                                <th>Notes</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!$progress): ?>
                                <tr><td colspan="3">No progress entries yet.</td></tr>
                            <?php endif; ?>
                            <?php foreach ($progress as $row): ?>
                                <tr>
                                    <td><?= htmlspecialchars($row['record_date']) ?></td>
                                    <td><?= $row['body_weight'] !== null ? htmlspecialchars($row['body_weight']) . ' lbs' : '-' ?></td>
                                    <td><?= htmlspecialchars($row['notes'] ?? '-') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>

            <section>
                <h2>Exercises Library</h2>
                <form method="post" class="grid grid-2">
                    <input type="hidden" name="action" value="add_exercise">
                    <label>Name
                        <input type="text" name="exercise_name" required>
                    </label>
                    <label>Muscle Group
                        <input type="text" name="muscle_group" placeholder="e.g. Back">
                    </label>
                    <div style="align-self:end">
                        <button type="submit">Save Exercise</button>
                    </div>
                </form>

                <ul>
                    <?php foreach ($exercises as $exercise): ?>
                        <li><?= htmlspecialchars($exercise['name']) ?></li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endif; ?>
    </div>
</body>
</html>


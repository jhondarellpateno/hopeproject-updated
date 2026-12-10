<?php
$error = '';
$formValues = [
    'name' => '',
    'email' => '',
    'address' => '',
    'age' => '',
    'sex' => '',
    'contactno' => '',
    'dob' => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    include 'mental-health-db.php';

    foreach ($formValues as $field => $value) {
        $formValues[$field] = trim($_POST[$field] ?? '');
    }

    $name = trim(preg_replace('/\s+/', ' ', $_POST['name'] ?? ''));
    $email = strtolower(trim($_POST['email'] ?? ''));
    $formValues['name'] = $name;
    $formValues['email'] = $email;
    $address = $formValues['address'];
    $age = false;
    $sex = $formValues['sex'];
    $contactNo = $formValues['contactno'];
    $dobInput = $formValues['dob'];
    $birthDate = DateTime::createFromFormat('!Y-m-d', $dobInput);
    $dateErrors = DateTime::getLastErrors();
    $validBirthDate = $birthDate
        && ($dateErrors === false || ($dateErrors['warning_count'] === 0 && $dateErrors['error_count'] === 0))
        && $birthDate->format('Y-m-d') === $dobInput
        && $birthDate <= new DateTime('today');
    if ($validBirthDate) {
        $age = date_diff($birthDate, date_create('today'))->y;
        $formValues['age'] = (string) $age;
    }

    if ($name === '' || $email === '' || $address === '' || $sex === '' || $contactNo === '' || $dobInput === '' || ($_POST['password'] ?? '') === '') {
        $error = 'Please complete all required fields.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
    } elseif (!in_array($sex, ['Male', 'Female', 'Other'], true)) {
        $error = 'Please select a valid sex.';
    } elseif (!$validBirthDate) {
        $error = 'Please enter a valid date of birth.';
    }
    if ($error === '' && ($age < 1 || $age > 120)) {
        $error = 'Please enter a valid date of birth.';
    }

    if ($error === '') {
        $emailCheck = $conn->prepare('SELECT user_id FROM users WHERE LOWER(TRIM(email)) = ? LIMIT 1');
        if ($emailCheck === false) {
            die('Unable to check the email address.');
        }
        $emailCheck->bind_param('s', $email);
        if (!$emailCheck->execute()) {
            die('Unable to check the email address.');
        }
        $emailExists = $emailCheck->get_result()->num_rows > 0;
        $emailCheck->close();
        if ($emailExists) {
            $error = 'This email address is already registered.';
        } else {
            $nameCheck = $conn->prepare('SELECT user_id FROM users WHERE LOWER(TRIM(name)) = LOWER(?) LIMIT 1');
            if ($nameCheck === false) {
                die('Unable to check the account name.');
            }
            $nameCheck->bind_param('s', $name);
            if (!$nameCheck->execute()) {
                die('Unable to check the account name.');
            }
            $nameExists = $nameCheck->get_result()->num_rows > 0;
            $nameCheck->close();
            if ($nameExists) {
                $error = 'An account with this name already exists.';
            }
        }
    }
    $profilePicture = '';
    $uploadError = $_FILES['profilepic']['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($error === '' && $uploadError !== UPLOAD_ERR_NO_FILE) {
        if ($uploadError !== UPLOAD_ERR_OK) {
            $error = 'The profile photo could not be uploaded.';
        } else {
            $imageInfo = @getimagesize($_FILES['profilepic']['tmp_name']);
            if ($imageInfo === false) {
                $error = 'Please choose a valid image for your profile photo.';
            } else {
                $profilePicture = file_get_contents($_FILES['profilepic']['tmp_name']);
                if ($profilePicture === false) {
                    $error = 'The profile photo could not be read.';
                }
            }
        }
    }

    if ($error === '') {
        $profileColumn = $conn->query("SHOW COLUMNS FROM users LIKE 'profilepic'");
        if ($profileColumn === false) {
            die('Unable to verify the user profile fields.');
        }

        $hashedPassword = password_hash($_POST['password'], PASSWORD_DEFAULT);
        $userType = 'Student';
        $userStatus = 'Approved';
        $dateOfBirth = $birthDate->format('Y-m-d');

        if ($profileColumn->num_rows > 0) {
            $statement = $conn->prepare('INSERT INTO users (name, email, password, age, sex, address, date_of_birth, contactno, user_type, user_status, profilepic) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            if ($statement === false) {
                die('Unable to prepare the account registration.');
            }
            $statement->bind_param('sssissssssb', $name, $email, $hashedPassword, $age, $sex, $address, $dateOfBirth, $contactNo, $userType, $userStatus, $profilePicture);
            if ($profilePicture !== '' && !$statement->send_long_data(10, $profilePicture)) {
                $error = 'The profile photo could not be saved.';
            }
        } else {
            $statement = $conn->prepare('INSERT INTO users (name, email, password, age, sex, address, date_of_birth, contactno, user_type, user_status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            if ($statement === false) {
                die('Unable to prepare the account registration.');
            }
            $statement->bind_param('sssissssss', $name, $email, $hashedPassword, $age, $sex, $address, $dateOfBirth, $contactNo, $userType, $userStatus);
        }

        if ($error === '') {
            if ($statement->execute()) {
                require_once __DIR__ . '/activity-log-schema.php';
                logActivity($conn, (int) $conn->insert_id, $name, $userType, 'Account Created', 'Student self-registration completed.');
                header('Location: mental-health-login.php?registered=1');
                exit;
            }
            $error = 'Unable to create your account. Please check your details and try again.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Create Account | H.O.P.E.</title>
    <link rel="stylesheet" href="../assets/css/mental-health-signup.css">
</head>

<body>
    <nav class="navbar">
        <div class="nav-container">
            <a class="portal-brand-link" href="../index.php"><img src="../images/hope-logo.png" alt="H.O.P.E." class="logo"></a>
            <div class="nav-container2">
                <ul>
                    <li><a href="../index.php#home">Home</a></li>
                    <li><a href="mental-health-login.php">Login</a></li>
                    <li><a href="mental-health-signup.php" aria-current="page">Sign Up</a></li>
                </ul>
            </div>
        </div>
    </nav>
    <main class="registercontainer1">
        <div class="auth-layout auth-register-layout">
            <aside class="auth-side-panel">
                <span class="auth-eyebrow">A SUPPORTIVE COMMUNITY</span>
                <h2>Take a confident first step toward wellbeing.</h2>
                <ul class="auth-benefits signup-feature-list">
                    <li>
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                            <circle cx="12" cy="12" r="9"></circle>
                            <path d="m8 12 2.5 2.5L16 9"></path>
                        </svg>
                        <span>Instant account activation</span>
                    </li>
                    <li>
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                            <rect x="3" y="5" width="18" height="16" rx="2"></rect>
                            <path d="M16 3v4M8 3v4M3 10h18"></path>
                        </svg>
                        <span>Easy appointment scheduling</span>
                    </li>
                    <li>
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                            <path d="M20 11.5a7.5 7.5 0 0 1-7.5 7.5H7l-4 2v-6a7.5 7.5 0 1 1 17-3.5Z"></path>
                            <path d="M8 11h8M8 14h5"></path>
                        </svg>
                        <span>Confidential guidance chat</span>
                    </li>
                </ul>
                <p class="auth-switch-copy">Already have an account? <a href="mental-health-login.php">Sign in</a></p>
            </aside>

            <section class="registercontainer2 signup-form-card" aria-labelledby="signup-title">
                <div class="registercontainer3">
                    <span class="auth-eyebrow">JOIN H.O.P.E.</span>
                    <h1 id="signup-title">Create Account</h1>
                    <p class="signup-intro">Fill in your details to join H.O.P.E.</p>
                    <?php if ($error !== ''): ?>
                        <p class="signup-error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
                    <?php endif; ?>
                    <form class="signup-form-grid" method="POST" action="" enctype="multipart/form-data">
                        <div class="signup-field">
                            <label for="name">Full Name</label>
                            <input id="name" name="name" type="text" autocomplete="name" value="<?= htmlspecialchars($formValues['name'], ENT_QUOTES, 'UTF-8') ?>" required>
                        </div>
                        <div class="signup-field">
                            <label for="email">Email</label>
                            <input id="email" name="email" type="email" autocomplete="email" value="<?= htmlspecialchars($formValues['email'], ENT_QUOTES, 'UTF-8') ?>" required>
                        </div>
                        <div class="signup-field">
                            <label for="address">ID / Address</label>
                            <input id="address" name="address" type="text" placeholder="Address or ID (e.g. GC-, FAC-)" value="<?= htmlspecialchars($formValues['address'], ENT_QUOTES, 'UTF-8') ?>" required>
                        </div>
                        <div class="signup-field">
                            <label for="password">Password</label>
                            <input id="password" name="password" type="password" autocomplete="new-password" placeholder="Create Password" required>
                        </div>
                        <div class="signup-field">
                            <label for="age">Age</label>
                            <input id="age" name="age" type="number" min="0" max="120" value="<?= htmlspecialchars($formValues['age'], ENT_QUOTES, 'UTF-8') ?>" required>
                        </div>
                        <div class="signup-field">
                            <label for="sex">Sex</label>
                            <select id="sex" name="sex" required>
                                <option value="">Select</option>
                                <?php foreach (['Male', 'Female', 'Other'] as $sexOption): ?>
                                    <option value="<?= $sexOption ?>" <?= $formValues['sex'] === $sexOption ? 'selected' : '' ?>><?= $sexOption ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="signup-field">
                            <label for="contactno">Contact No.</label>
                            <input id="contactno" name="contactno" type="tel" autocomplete="tel" value="<?= htmlspecialchars($formValues['contactno'], ENT_QUOTES, 'UTF-8') ?>" required>
                        </div>
                        <div class="signup-field">
                            <label for="dob">Date of Birth</label>
                            <input id="dob" name="dob" type="date" max="<?= date('Y-m-d') ?>" value="<?= htmlspecialchars($formValues['dob'], ENT_QUOTES, 'UTF-8') ?>" required>
                        </div>
                        <div class="signup-field signup-field-full">
                            <label for="profilepic">Profile Photo (Optional)</label>
                            <input id="profilepic" name="profilepic" type="file" accept="image/*">
                        </div>
                        <div class="signup-field signup-field-full">
                            <button class="signup-submit" type="submit">Register</button>
                        </div>
                    </form>
                </div>
            </section>
        </div>
    </main>
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const dob = document.getElementById('dob');
            const age = document.getElementById('age');
            if (!dob || !age) return;

            function updateAge() {
                if (!dob.value) {
                    age.value = '';
                    return;
                }
                const birthDate = new Date(dob.value + 'T00:00:00');
                const today = new Date();
                let years = today.getFullYear() - birthDate.getFullYear();
                const beforeBirthday = today.getMonth() < birthDate.getMonth() || (today.getMonth() === birthDate.getMonth() && today.getDate() < birthDate.getDate());
                if (beforeBirthday) years--;
                age.value = years >= 0 ? years : '';
            }
            dob.addEventListener('change', updateAge);
            updateAge();
        });
    </script>
</body>

</html>
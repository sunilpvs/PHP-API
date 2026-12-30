<?php



require_once __DIR__ . '/../DbController.php';
require_once(__DIR__ . "/JWTHandler.php");
require_once(__DIR__ . "/../Logger.php");
require_once(__DIR__ . "/../utils/UserManagerSync.php");

class UserLogin
{
    private $conn;
    private $jwt;
    private $logger;
    private $managerSync;


    function __construct()
    {
        $this->conn = new DBController();
        $this->jwt = new JWTHandler();
        $debugMode = isset($config['generic']['DEBUG_MODE']) && in_array(strtolower($config['generic']['DEBUG_MODE']), ['1', 'true'], true);
        $logDir = __DIR__ . '/../logs';
        $this->logger = new Logger($debugMode, $logDir);
        $this->managerSync = new UserManagerSync($this->conn);
    }

    function validateUserLogin($username, $password, $entity_id)
    {
        // add d.id = 8 to the where clause to restrict login to only VMS_VENDOR role
        $sql = "SELECT a.id, a.user_name, a.password, a.code, a.status,
                b.f_name, b.l_name, a.email, b.mobile,
                c.Name AS ctype, d.user_role, a.entity_id
                FROM tbl_users a
                JOIN tbl_contact b ON a.contact_Id = b.Id
                JOIN tbl_contacttype c ON b.contacttype_Id = c.id
                JOIN tbl_user_modules um ON um.user_id = a.id
                JOIN tbl_user_role d ON um.user_role_id = d.id
                WHERE a.user_status = 1
                AND (a.user_name = ? OR a.email = ?)
                AND a.entity_id = ?
                AND d.id IN (1,6,7,8)
                LIMIT 1";
        // Run the query using the DBController's runSingle method
        $result = $this->conn->runSingle($sql, [$username, $username, $entity_id]);

        if (!$result) {
            // User not found
            return [0, 0];
        }


        $hash = $result['password'];
        $verify = password_verify($password, $hash);

        if ($verify) {
            try {
                $this->managerSync->syncFromM365ByUserId($result['id']);
            } catch (Throwable $e) {
                $this->logger->log(
                    'Failed to synchronize manager after successful login for user ' . $result['id'] . ': ' . $e->getMessage(),
                    'classes',
                    'Authentication'
                );
            }
        }

        return [$verify, $result];
    }

    function getAllUserDetails($username)
    {
        $result = $this->conn->runSingle(
            "SELECT * FROM vw_userprofile WHERE user_name = ? OR email = ? ORDER BY 
                                                        CASE
                                                            WHEN user_role = 'IT ADMIN' THEN 1
                                                            WHEN user_role = 'SUPER USER' THEN 2
                                                            WHEN user_role = 'VMS_ADMIN' THEN 3
                                                            WHEN user_role = 'VMS_MANAGEMENT' THEN 4
                                                            WHEN user_role = 'VMS_VENDOR' THEN 5
                                                            WHEN user_role = 'BASE_EMPLOYEE' THEN 6
                                                            ELSE 7
                                                        END
                                                    LIMIT 1",
            [$username, $username]
        );

        return $result;
    }



    function getUserData($row)
    {

        return [
            'user_name' => $row["user_name"],
            'f_name' => $row["f_name"],
            'l_name' => $row["l_name"],
            'mobile' => $row["mobile"],
            'dob' => $row["dob"],
            'address1' => $row["add1"],
            'address2' => $row["add2"],
            'city' => $row["city"],
            'state' => $row["state"],
            'country' => $row["country"],
            'email' => $row["email"],
            'personal_email' => $row["personal_email"],
            'status' => $row["status"],
            'user_role' => $row["user_role"],
            'joining_date' => $row["join_date"],
            'exit_date' => $row["exit_date"],
            'department' => $row["dept"],
            'designation' => $row["desig"],

        ];
    }

    function getToken()
    {

        $token = $_COOKIE['access_token'] ?? '';

        if (!$token) {
            $headers = getallheaders();
            if (isset($headers['Authorization']) && preg_match('/Bearer\s(\S+)/', $headers['Authorization'], $matches)) {
                $token = $matches[1];
            }
        }
        return $token;
    }

    function getUserIdFromJWT()
    {
        $token = $this->getToken(); // Retrieve the token


        // if token is not found, return error 
        if (!$token) {
            return null;
        }

        $decodedToken = $this->jwt->decodeJWT($token);

        $userId = $decodedToken['sub'] ?? null;

        if ($userId) {
            return $userId;
        } else {
            http_response_code(401);
            echo json_encode(["error" => "User ID not found in token"]);
            exit;
        }
    }

    function getEmailFromJWT()
    {
        $token = $this->getToken(); // Retrieve the token

        if (!$token) {
            http_response_code(401);
            echo json_encode(["error" => "Token not found"]);
            exit;
        }

        $decodedToken = $this->jwt->decodeJWT($token);

        $email = $decodedToken['username'] ?? null;

        if ($email) {
            return $email;
        } else {
            http_response_code(401);
            echo json_encode(["error" => "Email not found in token"]);
            exit;
        }
    }

    function getAllowedDomainsFromJWT()
    {
        $token = $this->getToken(); // Retrieve the token
        if (!$token) {
            http_response_code(401);
            echo json_encode(["error" => "Token not found"]);
            exit;
        }

        $decodedToken = $this->jwt->decodeJWT($token);

        // list of allowed domains for this user, used for frontend access control
        $allowed_domains = $decodedToken['allowed_domains'] ?? null;

        if ($allowed_domains) {
            return $allowed_domains;
        } else {
            http_response_code(401);
            echo json_encode(["error" => "Allowed domains not found in token"]);
            exit;
        }
    }

    function initiateForgotPassword($userId, $entityId, $token, $expiryMinutes)
    {
        $query = 'UPDATE tbl_password_resets
                    SET used_at = NOW()
                    WHERE user_id = ?
                    AND entity_id = ?
                    AND used_at IS NULL';
        $params = [$userId, $entityId];
        $this->logger->logQuery($query, $params, 'Invalidate Previous Password Reset Tokens');
        $this->conn->update($query, $params);

        $query = 'INSERT INTO tbl_password_resets(user_id, entity_id, token_hash, expires_at) VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL ? MINUTE))';
        $params = [$userId, $entityId, hash('sha256', $token), $expiryMinutes];
        $this->logger->logQuery($query, $params, 'Initiate Forgot Password');
        $result = $this->conn->insert($query, $params);
        if ($result > 0) {
            return true;
        }
        return false;
    }

    function changePassword($userId, $entityId, $newPassword, $resetRecordId)
    {
        $hashedPassword = password_hash($newPassword, PASSWORD_BCRYPT);
        $query = "UPDATE tbl_users SET password = ? WHERE id = ? AND entity_id = ?";
        $params = [$hashedPassword, $userId, $entityId];
        $this->logger->logQuery($query, $params, 'Change Password');
        $changePasswordResult = $this->conn->update($query, $params);



        // update tbl_password_resets to mark the token as used
        $query = "UPDATE tbl_password_resets SET used_at = NOW() WHERE id=?";
        $params = [$resetRecordId];
        $this->logger->logQuery($query, $params, 'Mark Password Reset Token as Used');
        $markTokenUsedResult = $this->conn->update($query, $params);

        if ($changePasswordResult > 0 && $markTokenUsedResult > 0) {
            return true;
        }
        return false;
    }

    function getValidPasswordResetRecord($userId, $entityId, $token)
    {
        $tokenHash = hash('sha256', $token);

        $query = "SELECT id
                    FROM tbl_password_resets
                    WHERE user_id = ?
                    AND entity_id = ?
                    AND token_hash = ?
                    AND used_at IS NULL
                    AND expires_at > NOW()
                    LIMIT 1";

        return $this->conn->runSingle($query, [$userId, $entityId, $tokenHash]);
    }

    public function isAllowedForVendorDump($userId)
    {
        $query = "SELECT COUNT(*) as user_role FROM tbl_user_modules um 
                    JOIN tbl_users u ON um.user_id = u.id WHERE u.id = ?
                    AND um.user_role_id IN (1, 6, 7)";
        $result = $this->conn->runSingle($query, [$userId]);
        // returns true if user has one of the roles that are allowed to access vendor dump data, false otherwise
        return $result['user_role'] > 0;
    }

    public function getMicrosoftAccessToken(){
        $microsoftToken = $_COOKIE['microsoft_access_token'] ?? null;

        if (!$microsoftToken) {
            $headers = getallheaders();
            if (isset($headers['Authorization']) && preg_match('/Bearer\s(\S+)/', $headers['Authorization'], $matches)) {
                $microsoftToken = $matches[1];
            }
        }

        if (!$microsoftToken) {
            http_response_code(401);
            echo json_encode(["error" => "Microsoft access token not found"]);
            exit;
        }

        return $microsoftToken;
    }
}

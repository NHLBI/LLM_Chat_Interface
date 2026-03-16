<?php
/*
Note that we had significant difficulty getting the CA Cert to be found,
and so the connection could not bind. The solution was to edit the file /etc/openldap/ldap.conf     
`TLS_CACERT /etc/pki/tls/certs/ca-bundle.crt`
*/

// Determine the environment dynamically
require_once '../get_config.php';

if (!function_exists('escape_ldap_filter_value')) {
    function escape_ldap_filter_value(string $value): string
    {
        if (function_exists('ldap_escape')) {
            return ldap_escape($value, '', LDAP_ESCAPE_FILTER);
        }

        $map = [
            '\\' => '\\5c',
            '*'  => '\\2a',
            '('  => '\\28',
            ')'  => '\\29',
            "\x00" => '\\00',
        ];
        return strtr($value, $map);
    }
}

function authorize($user)
{
    global $config;

    #die($user);
    $debugAuth = !empty($_GET['debug']) && $_GET['debug'] === '1';
    $normalizedUser = trim((string)$user);
    $normalizedUserId = preg_replace('/@.*/', '', $normalizedUser);

    // Accept comma/semicolon/whitespace-separated user lists and match case-insensitively.
    $authorizedUsersRaw = (string)($config['authorized']['users'] ?? '');
    $authorizedUsers = preg_split('/[,\s;]+/', $authorizedUsersRaw, -1, PREG_SPLIT_NO_EMPTY);
    $authorizedUsers = array_values(array_unique(array_map(
        'strtolower',
        array_map('trim', $authorizedUsers ?: [])
    )));
    $authorizedUserMatch = static function (array $candidates, array $allowed, bool $debug = false): bool {
        $normalizedCandidates = array_values(array_unique(array_map(
            'strtolower',
            array_map('trim', array_filter($candidates, static fn($v) => $v !== null && $v !== ''))
        )));

        if ($debug) {
            echo "<pre>Authorized users config (normalized):\n";
            print_r($allowed);
            echo "Candidate user ids:\n";
            print_r($normalizedCandidates);
            echo "</pre>";
        }

        foreach ($normalizedCandidates as $candidateUser) {
            if (in_array($candidateUser, $allowed, true)) {
                return true;
            }
        }
        return false;
    };

    // Fast path: direct OIDC/session identity matches configured authorized.users.
    $initialCandidates = [
        $normalizedUser,
        $normalizedUserId,
        !empty($_SESSION['user_data']['userid']) ? trim((string)$_SESSION['user_data']['userid']) : null,
    ];
    if ($authorizedUserMatch($initialCandidates, $authorizedUsers, $debugAuth)) {
        return true;
    }

    // LDAP server configuration
    $ldap_host = $config['ldap']['ldap_host'];
    $ldap_dn =  $config['ldap']['ldap_dn'];
    $ldap_user =  $config['ldap']['ldap_user'];
    $ldap_password = $config['ldap']['ldap_password'];

    // Connect to the LDAP server
    $ldap_connection = ldap_connect($ldap_host);

    if (!$ldap_connection) {
        die("Could not connect to LDAP server.");
    }

    // Set this to avoid issues with self-signed certificates
    ldap_set_option($ldap_connection, LDAP_OPT_REFERRALS, 0);
    ldap_set_option($ldap_connection, LDAP_OPT_PROTOCOL_VERSION, 3);

    // Authenticate the user
    if (!ldap_bind($ldap_connection, $ldap_user, $ldap_password)) {
        echo "LDAP bind error: " . ldap_error($ldap_connection). "\n";
        die("Failed to bind to LDAP server.\n");
    }

    // Search for the user and their group memberships
    // Prefer UPN when available; fall back to sAMAccountName/uid when no domain is present.
    $escapedUser = escape_ldap_filter_value((string)$user);
    if (strpos($user, '@') !== false) {
        // Try common email/UPN attributes when a domain is present.
        $search_filter = "(|(userPrincipalName=" . $escapedUser . ")(mail=" . $escapedUser . "))";
    } else {
        $search_filter = "(|(sAMAccountName=" . $escapedUser . ")(uid=" . $escapedUser . "))";
    }

    if ($debugAuth) {
        echo "<pre>LDAP search filter: " . htmlspecialchars($search_filter) . "</pre>";
    }
    $result = ldap_search($ldap_connection, $ldap_dn, $search_filter, array('memberof', 'sAMAccountName', 'userPrincipalName', 'mail'));

    if (!$result) {
        die("Error in search query: " . ldap_error($ldap_connection));
    }

    $entries = ldap_get_entries($ldap_connection, $result);

    if ($debugAuth) {
        echo "<pre>LDAP entries count: " . ($entries['count'] ?? 0) . "</pre>";
    }
    if (!empty($entries[0]['samaccountname'][0])) {
        $resolvedId = $entries[0]['samaccountname'][0];
        if ($debugAuth) {
            echo "<pre>Resolved sAMAccountName: " . htmlspecialchars($resolvedId) . "</pre>";
        }
        if (empty($_SESSION['user_data']['userid']) || $_SESSION['user_data']['userid'] !== $resolvedId) {
            $_SESSION['user_data']['userid'] = $resolvedId;
        }
    }
    // Second chance: if LDAP resolved a canonical account id, re-check authorized.users.
    $resolvedCandidates = [
        $entries[0]['samaccountname'][0] ?? null,
        $entries[0]['userprincipalname'][0] ?? null,
        $entries[0]['mail'][0] ?? null,
    ];
    if ($authorizedUserMatch($resolvedCandidates, $authorizedUsers, $debugAuth)) {
        return true;
    }

    if (!empty($entries[0]['memberof'])) {
        if ($debugAuth) {
            echo "<pre>LDAP memberof:\n";
            print_r($entries[0]['memberof']);
            echo "</pre>";
        }
    }

    $authorized_groups = array_filter(array_map('trim', explode(";", $config['authorized']['groups'])));
    if ($debugAuth) {
        echo "<pre>Authorized groups config (normalized):\n";
        print_r($authorized_groups);
        echo "</pre>";
    }
    
    // Check and print group memberships
    foreach($authorized_groups as $group) {
        if ($entries["count"] > 0) {
            if (isset($entries[0]['memberof'])) {
                for ($i = 0; $i < $entries[0]['memberof']["count"]; $i++) {
                    $memberOf = trim((string)$entries[0]['memberof'][$i]);
                    if (strcasecmp($memberOf, $group) === 0) {
                        if ($debugAuth) {
                            echo "<pre>Matched group: " . htmlspecialchars($memberOf) . "</pre>";
                        }
                        return true;
                        exit;
                    }
                }
            } else {
                #echo "No groups found for user.";
            }
        } else {
            #echo "User not found.";
        }
    }
    return false;

    // Close the connection
    ldap_unbind($ldap_connection);

}

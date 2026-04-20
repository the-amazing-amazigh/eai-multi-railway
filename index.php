<?php
// Multi-tenant CarrierWeb REST Proxy
// Stateless pass-through proxy for CarrierWeb EAI API

// Enable error reporting for debugging
error_reporting(E_ALL);
ini_set('display_errors', 0); // Don't show errors in output

// Configuration
$port = getenv('PORT') ?: 8080;
$carrierweb_base = getenv('CARRIERWEB_EAI_BASE') ?: 'https://eaiaws1.carrierweb.com/website/eai';

// Endpoint mappings
$endpoint_mappings = [
    '/api/vehicles' => 'cwReturnVehicles',
    '/api/positions' => 'cwReturnVehiclePositions',
    '/api/drivers' => 'cwReturnDrivers',
    '/api/trips' => 'cwReturnTrips',
    '/api/jobs' => 'cwReturnJobs',
    '/api/alarms' => 'cwReturnAlarms',
    '/api/landmarks' => 'cwReturnLandmarks',
];

// Health endpoints
$health_endpoints = ['/api/health', '/health', '/'];

// Get request info
$method = $_SERVER['REQUEST_METHOD'];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$path = rtrim($path, '/'); // Remove trailing slash for consistency

// CORS headers
function send_cors_headers() {
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Headers: authorization, content-type');
    header('Access-Control-Allow-Methods: GET, OPTIONS');
}

// Handle OPTIONS preflight
if ($method === 'OPTIONS') {
    send_cors_headers();
    http_response_code(204);
    exit;
}

// Always send CORS headers for actual requests
send_cors_headers();

// Health check
if (in_array($path, $health_endpoints)) {
    header('Content-Type: application/json');
    echo json_encode([
        'status' => 'ok',
        'service' => 'cwapi-proxy',
        'time' => date('c')
    ]);
    exit;
}

// Only GET requests allowed for data endpoints
if ($method !== 'GET') {
    http_response_code(405);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

// Authentication check
function get_auth_credentials() {
    $headers = getallheaders();
    $auth_header = $headers['Authorization'] ?? $headers['authorization'] ?? null;
    
    if (!$auth_header || !str_starts_with($auth_header, 'Basic ')) {
        return null;
    }
    
    $encoded = substr($auth_header, 6);
    $decoded = base64_decode($encoded);
    if ($decoded === false) {
        return null;
    }
    
    return $decoded;
}

$credentials = get_auth_credentials();
if (!$credentials) {
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Authorization header required']);
    exit;
}

// Determine target table
$table = null;
if (isset($endpoint_mappings[$path])) {
    $table = $endpoint_mappings[$path];
} elseif (preg_match('#^/api/table/([A-Za-z0-9_]+)$#', $path, $matches)) {
    $table = $matches[1];
} else {
    http_response_code(404);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Endpoint not found']);
    exit;
}

// Parse query parameters
$query_params = [];
parse_str($_SERVER['QUERY_STRING'] ?? '', $query_params);
$limit = isset($query_params['limit']) ? (int)$query_params['limit'] : 1000;
$limit = max(1, min(10000, $limit)); // Clamp between 1 and 10000

// Build upstream URL
$upstream_url = $carrierweb_base . '/' . $table . '.php?limit=' . $limit;

// Make request to CarrierWeb
$ch = curl_init();
curl_setopt_array($ch, [
    CURLOPT_URL => $upstream_url,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 30,
    CURLOPT_USERPWD => $credentials,
    CURLOPT_HTTPHEADER => [
        'Accept: application/json, text/xml',
        'User-Agent: cwapi-proxy/1.0'
    ],
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_FOLLOWLOCATION => false,
]);

$response = curl_exec($ch);
$http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$curl_error = curl_error($ch);
curl_close($ch);

// Handle cURL errors
if ($curl_error) {
    http_response_code(502);
    header('Content-Type: application/json');
    echo json_encode([
        'error' => 'Failed to connect to CarrierWeb',
        'details' => $curl_error,
        'tried_url' => $upstream_url
    ]);
    exit;
}

// Handle HTTP errors from upstream
if ($http_code >= 400) {
    if ($http_code === 401 || $http_code === 403) {
        http_response_code($http_code);
        header('Content-Type: application/json');
        echo json_encode([
            'error' => 'CarrierWeb rejected credentials',
            'tried_url' => $upstream_url
        ]);
        exit;
    }
    
    // Check if response is HTML (error page)
    if (str_starts_with(strtolower(trim($response)), '<!doctype') || str_starts_with(strtolower(trim($response)), '<html')) {
        http_response_code(502);
        header('Content-Type: application/json');
        echo json_encode([
            'error' => 'CarrierWeb returned HTML error page',
            'hint' => 'Check CARRIERWEB_EAI_BASE environment variable',
            'tried_url' => $upstream_url,
            'sample_response' => substr($response, 0, 200)
        ]);
        exit;
    }
    
    // Other HTTP errors
    http_response_code($http_code);
    header('Content-Type: application/json');
    echo json_encode([
        'error' => 'CarrierWeb returned error',
        'status' => $http_code,
        'tried_url' => $upstream_url,
        'sample_response' => substr($response, 0, 500)
    ]);
    exit;
}

// Parse response
$data = null;
$content_type = strtolower(trim($response));
$is_json = str_starts_with($content_type, '{') || str_starts_with($content_type, '[');
$is_xml = str_starts_with($content_type, '<');

if ($is_json) {
    $parsed = json_decode($response, true);
    if (json_last_error() === JSON_ERROR_NONE) {
        $data = $parsed['data'] ?? $parsed;
    } else {
        http_response_code(502);
        header('Content-Type: application/json');
        echo json_encode([
            'error' => 'Invalid JSON response from CarrierWeb',
            'json_error' => json_last_error_msg(),
            'tried_url' => $upstream_url
        ]);
        exit;
    }
} elseif ($is_xml) {
    $xml = simplexml_load_string($response);
    if ($xml === false) {
        http_response_code(502);
        header('Content-Type: application/json');
        echo json_encode([
            'error' => 'Invalid XML response from CarrierWeb',
            'tried_url' => $upstream_url
        ]);
        exit;
    }
    
    // Convert XML to array and find the first array-like structure
    $xml_array = json_decode(json_encode($xml), true);
    $data = find_first_array($xml_array);
    
    if ($data === null) {
        $data = $xml_array; // Fallback to full structure
    }
} else {
    // Unknown format, treat as raw data
    $data = $response;
}

// Count items
$count = 0;
if (is_array($data)) {
    $count = count($data);
} elseif (is_string($data)) {
    $count = strlen($data);
}

// Send final response
header('Content-Type: application/json');
echo json_encode([
    'data' => $data,
    'count' => $count,
    'table' => $table
]);

// Helper function to find the first array in nested structure
function find_first_array($structure) {
    if (is_array($structure)) {
        // Check if this looks like a list of items (numeric keys)
        $keys = array_keys($structure);
        if (count($keys) > 0 && $keys[0] === 0) {
            return $structure;
        }
        
        // Otherwise, search nested arrays
        foreach ($structure as $value) {
            $result = find_first_array($value);
            if ($result !== null) {
                return $result;
            }
        }
    }
    
    return null;
}
?>

<?php
/**
 * Exercise the actual Dashboard controller without a database or network.
 * Only CI's runtime boundaries are replaced; warnings and missing model loads
 * are fatal. Do not ship this fixture in the web image.
 *
 * Run: php tests/live-dashboard-smoke.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('BASEPATH', __DIR__);
define('DASHBOARD_DEFAULT_QSOS_COUNT', 10);

set_error_handler(static function ($severity, $message, $file, $line) {
    throw new ErrorException($message, 0, $severity, $file, $line);
});

function __($text) { return $text; }
function _ngettext($singular, $plural, $count) { return $count === 1 ? $singular : $plural; }
function redirect($path) { throw new RuntimeException('redirect to ' . $path); }
function check($condition, string $message) {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

final class TestSession {
    public function __construct(private array $data) {}
    public function userdata($key) { return $this->data[$key] ?? null; }
    public function set_userdata($key, $value) { $this->data[$key] = $value; }
}

final class TestQuery {
    public function __construct(private array $rows) {}
    public function result() { return $this->rows; }
    public function num_rows() { return count($this->rows); }
}

final class TestStats {
    public function get_qso_counts($locations) {
        check($locations === [42], 'QSO counts not scoped to the active logbook');
        return ['today' => 1, 'total' => 8, 'month' => 3, 'year' => 7];
    }
    public function dashboard_stats_batch($locations, $bands = null) {
        check($locations === [42], 'Dashboard stats not scoped to the active logbook');
        $stats = ['Unique_Callsigns' => 5];
        foreach (['QSL' => ['Sent','Received','Requested'], 'eQSL' => ['Sent','Received'],
                  'LoTW' => ['Sent','Received'], 'QRZ' => ['Sent','Received'],
                  'ClubLog' => ['Sent','Received']] as $type => $metrics) {
            foreach ($metrics as $metric) {
                $stats[$type . '_' . $metric] = 0;
                $stats[$type . '_' . $metric . '_today'] = 0;
            }
        }
        // The initial dashboard's DXCC breakdown must be band-aware.
        if ($bands !== null) {
            check($bands === ['20m'], 'Incorrect DXCC band filter');
            $stats['DXCC_Groups'] = ['hf' => ['qsos' => 8, 'worked' => 1]];
        }
        return $stats;
    }
    public function get_last_qsos($count, $locations) {
        check($count === 10 && $locations === [42], 'Latest QSO selection changed');
        return new TestQuery([(object) ['COL_PRIMARY_KEY' => 7]]);
    }
}

final class TestWorker {
    public array $topics = [];
    public function __construct(private bool $enabled) {}
    public function is_enabled() { return $this->enabled; }
    public function user_qso_topic($user) { return 'qso.' . $user; }
    public function register_topic($topic) { $this->topics[] = $topic; }
    public function create_token($topic) { return 'fixture-' . $topic; }
}

final class TestOutput {
    public string $type = '';
    public string $body = '';
    public function set_content_type($type) { $this->type = $type; return $this; }
    public function set_output($body) { $this->body = $body; return $this; }
}

final class TestLotw {
    public function lotw_cert_expired($id, $date) { return false; }
    public function lotw_cert_expiring($id, $date) { return false; }
    public function lotw_cert_qsoenddate_expired($id, $date) { return false; }
    public function lotw_cert_qsoenddate_expiring($id, $date) { return false; }
}

final class TestLoader {
    public array $views = [];
    public array $loaded = [];

    public function __construct(private CI_Controller $owner, private bool $workerEnabled) {}
    public function model($name) {
        if (in_array($name, $this->loaded, true)) return;
        $this->loaded[] = $name;
        $this->owner->$name = match ($name) {
            'logbook_model' => new TestStats(),
            'Lotw_model' => new TestLotw(),
            'logbooks_model' => new class {
                public function list_logbook_relationships($book) {
                    check($book === 1, 'Unexpected station logbook');
                    return [42];
                }
            },
            'stations' => new class {
                public function find_active() { return 42; }
                public function all_of_user() { return new TestQuery([42]); }
            },
            'setup_model' => new class {
                public function getCountryCount() { return 2; }
                public function getLogbookCount() { return 1; }
                public function getLocationCount() { return 1; }
                public function checkThemesWithoutMode() { return []; }
            },
            'cat' => new class {
                public function recent_status() { return []; }
            },
            'vucc' => new class {
                public function fetchVuccSummary($band = null) { return []; }
            },
            'dayswithqso_model' => new class {
                public function getCurrentStreak() { return ['highstreak' => 3]; }
                public function getAlmostCurrentStreak() { return null; }
            },
            'bands' => new class {
                public function get_user_bands($award) { return ['20m']; }
            },
            'dxcc' => new class {
                public function list_current() { return new TestQuery([1, 2]); }
                public function list() { return new TestQuery([1, 2]); }
            },
            'user_options_model' => new class {
                public function set_option(...$args) {}
            },
            default => throw new RuntimeException('Unexpected model: ' . $name),
        };
    }
    public function library($name) {
        if ($name === 'worker') {
            $this->owner->worker = new TestWorker($this->workerEnabled);
        } elseif ($name !== 'form_validation') {
            throw new RuntimeException('Unexpected library: ' . $name);
        }
    }
    public function is_loaded($name) { return isset($this->owner->$name); }
    public function helper($name) {}
    public function view($name, $data = [], $return = false) {
        $this->views[$name] = $data;
        return $return ? 'fixture-view' : null;
    }
}

// Only actual autoloaded models are installed automatically. DXCC is NOT one.
#[AllowDynamicProperties]
class CI_Controller {
    public static bool $workerEnabled = false;
    public static bool $firstLogin = false;
    public static bool $authorized = true;
    public function __construct() {
        $this->load = new TestLoader($this, self::$workerEnabled);
        $this->load->model('stations');
        $this->load->model('logbooks_model');
        $this->load->model('user_options_model');
        $this->session = new TestSession(['user_id' => 9, 'active_station_logbook' => 1,
            'FirstLoginWizard' => self::$firstLogin ? 0 : 1, 'impersonate' => 0, 'clubstation' => 0]);
        $this->user_model = new class {
            public function authorize($minimum) { return CI_Controller::$authorized; }
        };
        $this->optionslib = new class {
            public function get_map_custom() { return '{}'; }
        };
        $this->output = new TestOutput();
    }
}

require __DIR__ . '/../application/controllers/Dashboard.php';

foreach ([false, true] as $workerEnabled) {
    foreach ([false, true] as $firstLogin) {
        CI_Controller::$workerEnabled = $workerEnabled;
        CI_Controller::$firstLogin = $firstLogin;
        $dashboard = new Dashboard();
        $dashboard->index();
        $data = $dashboard->load->views['interface_assets/header'];
        check(isset($dashboard->load->views['dashboard/index']), 'Dashboard view not reached');
        check($data['total_qsos'] === 8 && $data['current_streak'] === 3, 'Dashboard counts incorrect');
        check($data['dxcc_sections']['hf']['needed'] === 1, 'DXCC summary incorrect');
        check($data['is_first_login'] === $firstLogin, 'First login flow changed');
        check($data['dashboard_qso_worker'] === ($workerEnabled ? ['topic' => 'qso.9', 'token' => 'fixture-qso.9'] : null), 'QSO worker token incorrect');
        check($dashboard->worker->topics === ($workerEnabled ? ['radios_user.9','qso.9'] : []), 'Worker topics changed');
    }
}

// Real live endpoints and initial render agree.
$dashboard = new Dashboard();
$dashboard->live_recent_qsos();
$partial = $dashboard->load->views['dashboard/partial/recent_qsos'];
check($partial['last_qsos_list']->result()[0]->COL_PRIMARY_KEY === 7, 'Recent QSO partial not refreshed');
$dashboard->live_summary();
check($dashboard->output->type === 'application/json', 'Invalid summary content type');
check(json_decode($dashboard->output->body, true, flags: JSON_THROW_ON_ERROR) === [
    'total_qsos' => 8, 'year_qsos' => 7, 'month_qsos' => 3, 'todays_qsos' => 1,
    'current_streak' => '3 Days', 'unique_callsigns' => 5,
], 'Live summary does not match the initial dashboard');

CI_Controller::$authorized = false;
try {
    new Dashboard();
    throw new LogicException('Unauthenticated user was not redirected');
} catch (RuntimeException $e) {
    check($e->getMessage() === 'redirect to user/login', 'Incorrect unauthorized behavior');
}

echo "PASS: 4 dashboard variants, recent-QSO partial, live summary, unauthorized request\n";

<?php
/**
 * confirmer_api.php - Order confirmers app API (login + today orders)
 * Upload to: public_html/jibli/public/
 *
 * POST JSON + Header: X-App-Key
 * action = login  : { login, password }  -> { token, name, role }
 * action = orders : { token }            -> { orders: [...] }
 * action = logout : { token }
 *
 * ASCII only on purpose (no Arabic text) to avoid encoding corruption.
 */

header('Content-Type: application/json; charset=utf-8');

$SECRET = 'JibliConfirm#2026$Auth';
$key = isset($_SERVER['HTTP_X_APP_KEY']) ? $_SERVER['HTTP_X_APP_KEY'] : (isset($_POST['key']) ? $_POST['key'] : '');
if (!hash_equals($SECRET, (string) $key)) {
    http_response_code(403);
    echo json_encode(array('success' => false, 'message' => 'forbidden'));
    exit;
}

$raw = file_get_contents('php://input');
$input = json_decode($raw, true);
if (!is_array($input)) {
    $input = $_POST;
}

$action = isset($input['action']) ? (string) $input['action'] : '';
$token  = isset($input['token']) ? (string) $input['token'] : '';

require __DIR__ . '/../vendor/autoload.php';
$app = require_once __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Hash;
use Illuminate\Database\Schema\Blueprint;
use Carbon\Carbon;

$TZ = 'Africa/Algiers';

try {
    if (!Schema::hasTable('confirmer_tokens')) {
        Schema::create('confirmer_tokens', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('user_id');
            $table->string('token', 64)->unique();
            $table->integer('created_at')->nullable();
            $table->integer('expires_at')->nullable();
            $table->integer('last_used_at')->nullable();
            $table->index('user_id');
        });
    }
} catch (\Throwable $e) {
    // table already exists
}

function jc_json($ok, $payload, $code = 200) {
    http_response_code($code);
    echo json_encode(array_merge(array('success' => $ok), $payload), JSON_UNESCAPED_UNICODE);
    exit;
}

function jc_token_valid($token) {
    if (strlen($token) < 16) {
        return null;
    }
    $row = DB::table('confirmer_tokens')->where('token', $token)->first();
    if (!$row) {
        return null;
    }
    if ($row->expires_at && time() > $row->expires_at) {
        DB::table('confirmer_tokens')->where('id', $row->id)->delete();
        return null;
    }
    DB::table('confirmer_tokens')->where('id', $row->id)->update(array('last_used_at' => time()));
    return (int) $row->user_id;
}

// Normalize a phone to its last 9 digits: 0669387819 / +213669387819 -> 669387819
function jc_phone_key($phone) {
    $d = preg_replace('/[^0-9]/', '', (string) $phone);
    if ($d === '') {
        return '';
    }
    if (strlen($d) > 9 && substr($d, 0, 3) === '213') {
        $d = substr($d, 3);
    }
    while (strlen($d) > 9 && $d[0] === '0') {
        $d = substr($d, 1);
    }
    if (strlen($d) > 9) {
        $d = substr($d, -9);
    }
    return $d;
}

function jc_is_admin($userId) {
    return DB::table('model_has_roles as mhr')
        ->join('roles as r', 'r.id', '=', 'mhr.role_id')
        ->where('mhr.model_id', $userId)
        ->where('mhr.model_type', 'App\\Models\\User')
        ->where('r.name', 'admin')
        ->exists();
}

try {

    if ($action === 'login') {
        $login = isset($input['login']) ? trim((string) $input['login']) : '';
        $password = isset($input['password']) ? (string) $input['password'] : '';

        if ($login === '' || $password === '') {
            jc_json(false, array('message' => 'missing_fields'), 400);
        }

        // accept: full email, phone, short username (amna -> amna@confirmer.jibli)
        $user = DB::table('users')
            ->where(function ($q) use ($login) {
                $q->where('email', $login)
                  ->orWhere('email', $login . '@confirmer.jibli')
                  ->orWhere('phone', $login);
            })
            ->first();

        if (!$user || !Hash::check($password, $user->password)) {
            usleep(700000);
            jc_json(false, array('message' => 'bad_credentials'), 401);
        }

        // allowed roles: admin + confirmer (restaurant "manager" accounts are NOT allowed)
        $allowedRoleIds = DB::table('roles')
            ->whereIn('name', array('admin', 'confirmer'))
            ->pluck('id')
            ->toArray();

        $roles = DB::table('model_has_roles as mhr')
            ->join('roles as r', 'r.id', '=', 'mhr.role_id')
            ->where('mhr.model_id', $user->id)
            ->where('mhr.model_type', 'App\\Models\\User')
            ->pluck('r.id')
            ->toArray();

        $allowed = array_values(array_intersect($roles, $allowedRoleIds));
        if (empty($allowed)) {
            jc_json(false, array('message' => 'not_allowed'), 403);
        }

        $token = bin2hex(random_bytes(24));
        DB::table('confirmer_tokens')->insert(array(
            'user_id'      => $user->id,
            'token'        => $token,
            'created_at'   => time(),
            'expires_at'   => time() + 30 * 24 * 3600,
            'last_used_at' => time(),
        ));

        $roleNames = DB::table('roles')->whereIn('id', $allowed)->pluck('name')->toArray();

        jc_json(true, array(
            'token' => $token,
            'user'  => array(
                'id'    => (int) $user->id,
                'name'  => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'role'  => in_array('admin', $roleNames, true) ? 'admin' : 'confirmer',
            ),
        ));
    }

    if ($action === 'logout') {
        if ($token !== '') {
            DB::table('confirmer_tokens')->where('token', $token)->delete();
        }
        jc_json(true, array());
    }

    // every other action needs a valid token
    $userId = jc_token_valid($token);
    if (!$userId) {
        jc_json(false, array('message' => 'unauthorized'), 401);
    }

    if ($action === 'orders') {
        $dayStart = Carbon::today($TZ)->startOfDay()->format('Y-m-d H:i:s');
        $dayEnd   = Carbon::today($TZ)->endOfDay()->format('Y-m-d H:i:s');

        $rows = DB::table('orders as o')
            ->leftJoin('users as u', 'u.id', '=', 'o.user_id')
            ->leftJoin('users as d', 'd.id', '=', 'o.driver_id')
            ->leftJoin('order_statuses as os', 'os.id', '=', 'o.order_status_id')
            ->whereBetween('o.created_at', array($dayStart, $dayEnd))
            ->orderBy('o.id', 'desc')
            ->select(
                'o.id as order_id',
                'o.order_status_id',
                'u.name as customer_name',
                'u.phone as customer_phone',
                'd.name as driver_name',
                'd.phone as driver_phone',
                'o.created_at',
                'o.updated_at',
                'o.taken_at',
                'o.delivered_at',
                DB::raw("(SELECT m.name FROM product_orders po
                          JOIN products p ON p.id = po.product_id
                          JOIN markets m ON m.id = p.market_id
                          WHERE po.order_id = o.id LIMIT 1) as market_name"),
                DB::raw("(SELECT COALESCE(NULLIF(m.phone,''), NULLIF(m.mobile,'')) FROM product_orders po
                          JOIN products p ON p.id = po.product_id
                          JOIN markets m ON m.id = p.market_id
                          WHERE po.order_id = o.id LIMIT 1) as market_phone"),
                DB::raw("(SELECT os2.status FROM order_statuses os2 WHERE os2.id = o.order_status_id LIMIT 1) as status_name")
            )
            ->limit(300)
            ->get();

        $ids = array();
        foreach ($rows as $r) {
            $ids[] = $r->order_id;
        }

        $itemsByOrder = array();
        $histByOrder = array();

        $blacklistKeys = array();
        try {
            if (Schema::hasTable('customer_blacklist')) {
                $blacklistKeys = DB::table('customer_blacklist')->pluck('phone_key')->toArray();
            }
        } catch (\Throwable $e) {
            $blacklistKeys = array();
        }

        if (!empty($ids)) {
            $itemRows = DB::table('product_orders as po')
                ->leftJoin('products as p', 'p.id', '=', 'po.product_id')
                ->whereIn('po.order_id', $ids)
                ->select('po.order_id', 'p.name as product_name', 'po.price', 'po.quantity')
                ->get();
            foreach ($itemRows as $ir) {
                $itemsByOrder[$ir->order_id][] = array(
                    'name'  => $ir->product_name,
                    'qty'   => (int) $ir->quantity,
                    'price' => (float) $ir->price,
                );
            }

            if (Schema::hasTable('order_status_history')) {
                $histRows = DB::table('order_status_history')
                    ->whereIn('order_id', $ids)
                    ->orderBy('changed_at')
                    ->get();
                foreach ($histRows as $h) {
                    $histByOrder[$h->order_id][] = array(
                        'old' => $h->old_status,
                        'new' => (int) $h->new_status,
                        'at'  => (int) $h->changed_at,
                    );
                }
            }
        }

        $out = array();
        foreach ($rows as $o) {
            $createdTs = $o->created_at ? Carbon::parse($o->created_at, $TZ)->timestamp : null;

            $confirmedTs = null;
            foreach ((isset($histByOrder[$o->order_id]) ? $histByOrder[$o->order_id] : array()) as $h) {
                if ($confirmedTs === null && in_array($h['new'], array(2, 3, 4, 5), true)) {
                    $confirmedTs = $h['at'];
                }
            }

            $takenTs = $o->taken_at ? (int) $o->taken_at : null;
            $deliveredTs = $o->delivered_at ? (int) $o->delivered_at : null;

            // booking wait: freezes as soon as a driver booked it (or it was delivered)
            $waitMin = null;
            if ($createdTs) {
                $waitRef = $takenTs ? $takenTs : ($deliveredTs ? $deliveredTs : time());
                $waitMin = (int) round(($waitRef - $createdTs) / 60);
                if ($waitMin < 0) {
                    $waitMin = 0;
                }
            }

            $delayMin = null;
            if ($createdTs) {
                $ref = $deliveredTs ? $deliveredTs : time();
                $delayMin = (int) round(($ref - $createdTs) / 60);
                if ($delayMin < 0) {
                    $delayMin = 0;
                }
            }

            $confirmMin = ($confirmedTs && $createdTs)
                ? (int) round(($confirmedTs - $createdTs) / 60)
                : null;

            $items = isset($itemsByOrder[$o->order_id]) ? $itemsByOrder[$o->order_id] : array();
            $total = 0;
            foreach ($items as $it) {
                $total += $it['price'] * $it['qty'];
            }

            $customerKey = jc_phone_key($o->customer_phone);
            $statusId = (int) $o->order_status_id;
            $isConfirmed = in_array($statusId, array(2, 3, 4, 5), true) ? 1 : 0;

            $out[] = array(
                'order_id'       => (int) $o->order_id,
                'market_name'    => $o->market_name,
                'market_phone'   => $o->market_phone,
                'customer_name'  => $o->customer_name,
                'customer_phone' => $o->customer_phone,
                'customer_phone_key' => $customerKey,
                'customer_blacklisted' => ($customerKey !== '' && in_array($customerKey, $blacklistKeys, true)) ? 1 : 0,
                'driver_name'    => $o->driver_name,
                'driver_phone'   => $o->driver_phone,
                'status_id'      => (int) $o->order_status_id,
                'status_name'    => $o->status_name,
                'ordered_at'     => $createdTs ? Carbon::createFromTimestamp($createdTs, $TZ)->format('H:i') : null,
                'confirmed_at'   => $confirmedTs ? Carbon::createFromTimestamp($confirmedTs, $TZ)->format('H:i') : null,
                'confirm_min'    => $confirmMin,
                'taken_at'       => $takenTs ? Carbon::createFromTimestamp($takenTs, $TZ)->format('H:i') : null,
                'delivered_at'   => $deliveredTs ? Carbon::createFromTimestamp($deliveredTs, $TZ)->format('H:i') : null,
                'delay_min'      => $delayMin,
                'wait_min'       => $waitMin,
                'is_late_booking' => ($waitMin !== null && $waitMin > 20) ? 1 : 0,
                'is_delivered'   => $deliveredTs ? 1 : 0,
                'is_confirmed'   => $isConfirmed,
                'is_unbooked'    => (!$takenTs && !$deliveredTs && $isConfirmed && !in_array($statusId, array(6, 7), true)) ? 1 : 0,
                'items'          => $items,
                'items_total'    => round($total, 2),
            );
        }

        jc_json(true, array(
            'orders' => $out,
            'blacklist' => array_values($blacklistKeys),
            'server_time' => Carbon::now($TZ)->format('H:i'),
            'date' => Carbon::today($TZ)->format('Y-m-d'),
        ));
    }

    if ($action === 'blacklist_list' || $action === 'blacklist_add' || $action === 'blacklist_remove') {

        // list + add: any logged-in confirmer / admin
        // remove: admin only (avoid accidental deletion of a bad customer)
        if ($action === 'blacklist_remove' && !jc_is_admin($userId)) {
            jc_json(false, array('message' => 'not_allowed'), 403);
        }

        if (!Schema::hasTable('customer_blacklist')) {
            jc_json(false, array('message' => 'table_missing'), 500);
        }

        if ($action === 'blacklist_list') {
            $rows = DB::table('customer_blacklist')
                ->select('id', 'phone', 'phone_key', 'name', 'reason', 'orders_count', 'created_at')
                ->orderBy('id', 'desc')
                ->get();
            jc_json(true, array('blacklist' => $rows));
        }

        if ($action === 'blacklist_add') {
            $phone = isset($input['phone']) ? trim((string) $input['phone']) : '';
            $phoneKey = jc_phone_key($phone);
            if ($phoneKey === '' || strlen($phoneKey) < 9) {
                jc_json(false, array('message' => 'bad_phone'), 400);
            }
            $exists = DB::table('customer_blacklist')->where('phone_key', $phoneKey)->exists();
            if ($exists) {
                jc_json(false, array('message' => 'already_exists'), 409);
            }
            $id = DB::table('customer_blacklist')->insertGetId(array(
                'phone'       => $phone,
                'phone_key'   => $phoneKey,
                'name'        => isset($input['name']) ? substr((string) $input['name'], 0, 120) : null,
                'reason'      => isset($input['reason']) ? substr((string) $input['reason'], 0, 191) : null,
                'orders_count' => isset($input['orders_count']) ? (int) $input['orders_count'] : 0,
                'created_by'  => $userId,
                'created_at'  => Carbon::now($TZ)->format('Y-m-d H:i:s'),
            ));
            jc_json(true, array('id' => $id, 'phone_key' => $phoneKey));
        }

        if ($action === 'blacklist_remove') {
            $id = isset($input['id']) ? (int) $input['id'] : 0;
            $phoneKey = isset($input['phone']) ? jc_phone_key((string) $input['phone']) : '';
            if ($id > 0) {
                DB::table('customer_blacklist')->where('id', $id)->delete();
            } elseif ($phoneKey !== '') {
                DB::table('customer_blacklist')->where('phone_key', $phoneKey)->delete();
            } else {
                jc_json(false, array('message' => 'missing_fields'), 400);
            }
            jc_json(true, array('message' => 'deleted'));
        }
    }

    if ($action === 'create_confirmer' || $action === 'list_confirmers'
        || $action === 'reset_confirmer' || $action === 'delete_confirmer') {

        if (!jc_is_admin($userId)) {
            jc_json(false, array('message' => 'not_allowed'), 403);
        }

        $roleId = DB::table('roles')->where('name', 'confirmer')->value('id');
        if (!$roleId) {
            jc_json(false, array('message' => 'role_missing'), 500);
        }

        if ($action === 'list_confirmers') {
            $rows = DB::table('users as u')
                ->join('model_has_roles as mhr', function ($j) {
                    $j->on('mhr.model_id', '=', 'u.id')
                      ->where('mhr.model_type', '=', 'App\\Models\\User');
                })
                ->where('mhr.role_id', $roleId)
                ->select('u.id', 'u.name', 'u.email', 'u.phone', 'u.created_at')
                ->orderBy('u.id')
                ->get();
            jc_json(true, array('confirmers' => $rows));
        }

        if ($action === 'create_confirmer') {
            $name = isset($input['name']) ? trim((string) $input['name']) : '';
            $login = isset($input['login']) ? trim((string) $input['login']) : '';
            $password = isset($input['password']) ? (string) $input['password'] : '';

            if ($name === '' || $login === '' || strlen($password) < 6) {
                jc_json(false, array('message' => 'missing_fields'), 400);
            }

            $isEmail = (strpos($login, '@') !== false);
            $email = $isEmail ? $login : ($login . '@confirmer.jibli');
            $phone = $isEmail ? null : $login;

            $exists = DB::table('users')->where('email', $email)->exists();
            if ($exists) {
                jc_json(false, array('message' => 'already_exists'), 409);
            }

            $now = Carbon::now($TZ)->format('Y-m-d H:i:s');
            $newId = DB::table('users')->insertGetId(array(
                'name'       => $name,
                'email'      => $email,
                'phone'      => $phone,
                'password'   => Hash::make($password),
                'credit'     => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ));

            DB::table('model_has_roles')->insert(array(
                'role_id'    => $roleId,
                'model_type' => 'App\\Models\\User',
                'model_id'   => $newId,
            ));

            jc_json(true, array('user' => array(
                'id' => $newId, 'name' => $name, 'login' => $login, 'password' => $password,
            )));
        }

        if ($action === 'reset_confirmer') {
            $targetId = isset($input['user_id']) ? (int) $input['user_id'] : 0;
            $password = isset($input['password']) ? (string) $input['password'] : '';
            if ($targetId < 1 || strlen($password) < 6) {
                jc_json(false, array('message' => 'missing_fields'), 400);
            }
            $isConfirmer = DB::table('model_has_roles')
                ->where('model_id', $targetId)
                ->where('model_type', 'App\\Models\\User')
                ->where('role_id', $roleId)
                ->exists();
            if (!$isConfirmer) {
                jc_json(false, array('message' => 'not_found'), 404);
            }
            DB::table('users')->where('id', $targetId)->update(array(
                'password'   => Hash::make($password),
                'updated_at' => Carbon::now($TZ)->format('Y-m-d H:i:s'),
            ));
            DB::table('confirmer_tokens')->where('user_id', $targetId)->delete();
            jc_json(true, array('message' => 'password_reset'));
        }

        if ($action === 'delete_confirmer') {
            $targetId = isset($input['user_id']) ? (int) $input['user_id'] : 0;
            $isConfirmer = DB::table('model_has_roles')
                ->where('model_id', $targetId)
                ->where('model_type', 'App\\Models\\User')
                ->where('role_id', $roleId)
                ->exists();
            if (!$isConfirmer) {
                jc_json(false, array('message' => 'not_found'), 404);
            }
            DB::table('confirmer_tokens')->where('user_id', $targetId)->delete();
            DB::table('model_has_roles')
                ->where('model_id', $targetId)
                ->where('model_type', 'App\\Models\\User')
                ->where('role_id', $roleId)
                ->delete();
            jc_json(true, array('message' => 'deleted'));
        }
    }

    jc_json(false, array('message' => 'unknown_action'), 400);

} catch (\Throwable $e) {
    jc_json(false, array('message' => 'server_error', 'detail' => $e->getMessage()), 500);
}

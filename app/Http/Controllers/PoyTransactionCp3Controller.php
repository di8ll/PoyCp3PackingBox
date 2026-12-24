<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class POYTransactionCp3Controller extends Controller
{
    // =====================================================
    // LOGGING WRAPPER
    // Satu request scan = SATU baris log hasil:
    //   SCAN OK [INSERT] / SCAN OK [UPDATE]   -> sukses
    //   SCAN REJECTED [KODE]                  -> ditolak (alasan di KODE)
    //   VALIDATION FAILED                     -> input tidak lengkap/salah
    //   SERVER ERROR                          -> error server / database
    //   SLOW REQUEST                          -> request >= 1000 ms (peringatan)
    // Semua baris punya 'rid' (ID request) dan 'ms' (lama proses).
    // Request GET yang normal tidak dicatat supaya log tidak ramai.
    // =====================================================
    private function logRequestResponse(callable $func, Request $request)
    {
        $rid = substr(bin2hex(random_bytes(4)), 0, 8);
        $request->attributes->set('rid', $rid);
        $request->attributes->set('t0', microtime(true));

        $ep = $request->route() ? $request->route()->getActionMethod() : 'unknown';

        $context = [
            'rid'    => $rid,
            'ep'     => $ep,
            'method' => $request->method(),
            'uri'    => $request->fullUrl(),
            'ip'     => $request->ip(),
            'input'  => $request->only(['tracking_box_no', 'qty', 'grade', 'prob', 'bobbin', 'box_no']),
        ];

        try {
            $resp = $func();

            $ms = $this->elapsedMs($request);
            if ($ms !== null && $ms >= 1000) {
                Log::warning('SLOW REQUEST', [
                    'rid'    => $rid,
                    'ep'     => $ep,
                    'status' => method_exists($resp, 'getStatusCode') ? $resp->getStatusCode() : null,
                    'ms'     => $ms,
                    'input'  => $context['input'],
                ]);
            }

            return $resp;
        } catch (ValidationException $ve) {
            $this->safeRollback();

            Log::warning('VALIDATION FAILED', array_merge($context, [
                'errors' => $ve->errors(),
                'ms'     => $this->elapsedMs($request),
            ]));

            return response()->json([
                'error'   => 'Validation error',
                'details' => $ve->errors(),
            ], 422);
        } catch (\Throwable $e) {
            $this->safeRollback();

            // Log ringkas: pesan 1 baris + posisi di kode aplikasi saja
            // (tanpa stack trace vendor Laravel yang panjang).
            Log::error('SERVER ERROR', array_merge($context, [
                'exception' => class_basename($e),
                'message'   => $this->shortError($e),
                'at'        => $this->appTrace($e),
                'ms'        => $this->elapsedMs($request),
            ]));

            return response()->json([
                'error'   => 'Server error',
                'details' => $this->shortError($e),
            ], 500);
        }
    }

    /**
     * Ringkas pesan error jadi 1 baris (kode ORA-xxxxx kalau ada).
     */
    private function shortError(\Throwable $e): string
    {
        $msg = $e->getMessage();

        if (preg_match('/ORA-\d{5}:[^\r\n]*/', $msg, $m)) {
            return trim($m[0]);
        }

        return trim((string) strtok($msg, "\n"));
    }

    /**
     * Ambil beberapa frame trace yang berasal dari kode aplikasi (bukan vendor).
     */
    private function appTrace(\Throwable $e, int $limit = 4): array
    {
        $frames = [];

        foreach ($e->getTrace() as $t) {
            $file = $t['file'] ?? '';
            if ($file === '' || stripos($file, 'vendor') !== false) {
                continue;
            }

            $frames[] = basename($file) . ':' . ($t['line'] ?? '?') . ' ' . ($t['function'] ?? '');

            if (count($frames) >= $limit) {
                break;
            }
        }

        return $frames;
    }

    private function isUniqueViolation(\Throwable $e): bool
    {
        return stripos($e->getMessage(), 'ORA-00001') !== false;
    }

    /**
     * ORA-00001 (unique constraint) saat INSERT bukan error server, melainkan
     * data ganda (biasanya double scan / scan bersamaan). Cari penyebabnya
     * lalu kembalikan penolakan 422 yang jelas.
     * $ctx harus sudah berisi merge, sys, position, jdate, doff.
     */
    private function handleUniqueViolation(\Throwable $e, string $bobbin, string $boxNo, array $ctx)
    {
        $byBobbin = null;
        $byKey    = null;

        try {
            $byBobbin = DB::connection('oracle')
                ->table('XMF_TX_POY')
                ->where('BOBINNO', $bobbin)
                ->first();

            if (!$byBobbin) {
                $byKey = DB::connection('oracle')
                    ->table('XMF_TX_POY')
                    ->where('MERGE', $ctx['merge'] ?? null)
                    ->where('SYS', $ctx['sys'] ?? null)
                    ->where('POSITION', $ctx['position'] ?? null)
                    ->where('JDATE', $ctx['jdate'] ?? null)
                    ->where('DOFF', $ctx['doff'] ?? null)
                    ->first();
            }
        } catch (\Throwable $ignore) {
            //
        }

        $ctx += ['constraint' => $this->shortError($e)];

        if ($byBobbin) {
            $existingBox = strtoupper(trim($byBobbin->BOXNO ?? $byBobbin->boxno ?? ''));
            $sameBox     = ($existingBox === $boxNo);

            return $this->reject(
                $sameBox ? 'DUPLICATE_SAME_BOX' : 'DUPLICATE_OTHER',
                $sameBox
                    ? '❌ Bobbin sudah tersimpan di box ini'
                    : '❌ Bobbin sudah pernah discan',
                $ctx + ['existing_box' => $existingBox, 'cause' => 'double scan / scan bersamaan']
            );
        }

        if ($byKey) {
            return $this->reject(
                'DUPLICATE_KEY',
                '❌ Bobbin dengan kode yang sama sudah pernah discan',
                $ctx + [
                    'conflict_bobbin' => $byKey->BOBINNO ?? $byKey->bobinno ?? null,
                    'conflict_box'    => strtoupper(trim($byKey->BOXNO ?? $byKey->boxno ?? '')),
                    'cause'           => 'kombinasi merge/sys/position/jdate/doff sudah ada',
                ]
            );
        }

        return $this->reject(
            'DUPLICATE_UNKNOWN',
            '❌ Bobbin sudah pernah discan',
            $ctx + ['cause' => 'unique constraint, baris pemicu tidak ditemukan']
        );
    }

    /**
     * Lama proses request (milidetik) sejak logRequestResponse dimulai.
     */
    private function elapsedMs(?Request $request = null): ?int
    {
        $request = $request ?? request();
        $t0 = $request->attributes->get('t0');

        return $t0 ? (int) round((microtime(true) - $t0) * 1000) : null;
    }

    private function safeRollback(): void
    {
        try {
            $conn = DB::connection('oracle');
            if ($conn->transactionLevel() > 0) {
                $conn->rollBack();
            }
        } catch (\Throwable $ignore) {
            //
        }
    }

    /**
     * Log alasan penolakan + kembalikan response 422 yang seragam.
     * 'code' = kode mesin (untuk FE), 'message' = teks untuk user.
     */
    private function reject(string $code, string $message, array $ctx = [])
    {
        Log::warning("SCAN REJECTED [{$code}]", array_merge($ctx, [
            'message' => $message,
            'ms'      => $this->elapsedMs(),
        ]));

        return response()->json([
            'success' => false,
            'code'    => $code,
            'message' => $message,
        ], 422);
    }

    /**
     * Response JSON yang TIDAK boleh disimpan cache (browser/proxy/HP).
     */
    private function noCacheJson(array $data, int $status = 200)
    {
        return response()->json($data, $status)->withHeaders([
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma'        => 'no-cache',
            'Expires'       => '0',
        ]);
    }

    /**
     * Key cache untuk marker sesi packing sebuah box (dipakai bersama
     * oleh SEMUA device, karena disimpan di server).
     */
    private function sessionKey(string $boxNo): string
    {
        return 'poy_pack_session_' . str_replace(' ', '', strtoupper(trim($boxNo)));
    }

    /**
     * Parse bobbin POY 19 digit.
     *
     * FORMAT:
     * MERGE(6) + SYS(3) + POSITION(2)
     * + ENDNO(2) + 1 digit (diabaikan)
     * + JDATE(3) + DOFF(2)
     *
     * ENDNO = 2 digit mulai posisi 11 (index 0), angka 01-12
     * diganti abjad A-L (01=A ... 12=L).
     *
     * HANYA menerima 19 digit angka.
     */
    private function parseBobbin(string $bobbin): ?array
    {
        $bobbin = trim($bobbin);

        if ($bobbin === '' || !ctype_digit($bobbin)) {
            return null;
        }

        if (strlen($bobbin) !== 19) {
            return null;
        }

        return [
            'merge'    => substr($bobbin, 0, 6),
            'sys'      => substr($bobbin, 6, 3),
            'position' => substr($bobbin, 9, 2),
            'endno'    => $this->endNoToLetter(substr($bobbin, 11, 2)),
            'jdate'    => substr($bobbin, 14, 3),
            'doff'     => substr($bobbin, 17, 2),
        ];
    }

    /**
     * ENDNO: angka 2 digit 01-12 diganti abjad A-L
     * (01=A, 02=B, 03=C, ... 12=L). Di luar 01-12 -> null.
     */
    private function endNoToLetter(string $digits): ?string
    {
        $n = (int) $digits;

        return ($n >= 1 && $n <= 12) ? chr(64 + $n) : null;
    }

    /**
     * Bersihkan semua cache yang berkaitan dengan sebuah box.
     */
    private function forgetBoxCache(string $boxNo): void
    {
        $cleanBoxNo = str_replace(' ', '', strtoupper(trim($boxNo)));

        Cache::forget("poy_transactions_count_box_{$boxNo}");
        Cache::forget("poy_transactions_count_box_{$cleanBoxNo}");
        Cache::forget("merge_data_box_{$boxNo}");
        Cache::forget("merge_data_box_{$cleanBoxNo}");
        Cache::forget("merge_data_all");
        Cache::forget('tracking_box_' . $cleanBoxNo);
    }

    /**
     * Jadwalkan pembersihan cache TEPAT setelah transaksi commit
     * (bukan setelah response dibuat), supaya tidak ada celah di mana
     * request lain menyimpan angka lama ke cache.
     * Dipanggil dari dalam closure transaction().
     */
    private function forgetBoxCacheAfterCommit(string ...$boxNos): void
    {
        $boxNos = array_values(array_unique(array_filter($boxNos)));

        $callback = function () use ($boxNos) {
            foreach ($boxNos as $b) {
                $this->forgetBoxCache($b);
            }
        };

        try {
            $conn = DB::connection('oracle');

            if (method_exists($conn, 'afterCommit')) {
                $conn->afterCommit($callback);
                return;
            }
        } catch (\Throwable $ignore) {
            //
        }

        // Fallback: kalau afterCommit tidak tersedia, jalankan langsung.
        // (forgetBoxCache juga tetap dipanggil lagi setelah transaksi selesai.)
        $callback();
    }

    /**
     * Validasi format Tracking Box No: 11 karakter alfanumerik,
     * karakter ke-2 = 'P' atau 'F'.
     */
    private function isValidBoxFormat(string $boxNo): bool
    {
        return strlen($boxNo) === 11
            && ctype_alnum($boxNo)
            && ($boxNo[1] === 'P' || $boxNo[1] === 'F');
    }

    // =====================================================
    // DOWNGRADE vs TROLLEY
    //
    // Controller scan sticker downgrade (AdvancePoycp3Controller::store)
    // menyimpan bobbin dengan BOXNO = '' DAN TROLLYNO = '' (di Oracle
    // '' = NULL). Bobbin seperti ini BELUM masuk box, jadi saat scan box
    // harus di-UPDATE (bukan ditolak sebagai duplikat).
    //
    // ATURAN:
    //   Downgrade = BOXNO NULL  DAN TROLLYNO NULL
    //   Trolley   = BOXNO NULL  tapi TROLLYNO terisi (mis. 3T263220129)
    //   Di box    = BOXNO terisi
    // =====================================================

    /**
     * Ambil nilai kolom dari row Oracle (nama kolom bisa huruf besar/kecil),
     * dikembalikan uppercase + trim.
     */
    private function rowValue($row, string $col): string
    {
        return strtoupper(trim((string) ($row->{strtoupper($col)} ?? $row->{strtolower($col)} ?? '')));
    }

    /**
     * Bobbin hasil downgrade yang belum masuk box:
     * BOXNO NULL DAN TROLLYNO NULL.
     */
    private function isPendingDowngrade($row): bool
    {
        return $this->rowValue($row, 'BOXNO') === ''
            && $this->rowValue($row, 'TROLLYNO') === '';
    }

    /**
     * Bobbin masih di trolley: BOXNO NULL tapi TROLLYNO terisi.
     */
    private function isInTrolley($row): bool
    {
        return $this->rowValue($row, 'BOXNO') === ''
            && $this->rowValue($row, 'TROLLYNO') !== '';
    }

    /**
     * Reason dari downgrade dipertahankan. Kalau kosong / '0',
     * pakai reason dari input scan box.
     */
    private function resolveDowngradeReason($row, string $fallback): string
    {
        $r = trim((string) ($row->REASON ?? $row->reason ?? ''));

        return ($r !== '' && $r !== '0') ? $r : $fallback;
    }

    /**
     * Cek Reason downgrade vs Reason yang dipilih saat scan box
     * (dicek di awal, bersama pengecekan Grade).
     *
     * Reason downgrade yang kosong / '0' dianggap tidak ada, jadi tidak
     * dibandingkan (dan nanti dipakai reason dari input scan box).
     *
     * Return null kalau cocok / tidak perlu dicek,
     * atau reason downgrade (uppercase) kalau berbeda.
     */
    private function downgradeReasonMismatch($row, string $inputReason): ?string
    {
        $downgradeReason = strtoupper(trim((string) ($row->REASON ?? $row->reason ?? '')));

        if ($downgradeReason === '' || $downgradeReason === '0') {
            return null;
        }

        return $downgradeReason !== strtoupper(trim($inputReason))
            ? $downgradeReason
            : null;
    }

    // =====================================================
    // VALIDASI PREFIX BOBBIN SESUAI TIPE BOX
    //   Box karakter ke-2 'F' -> bobbin wajib diawali '3'
    //   Box karakter ke-2 'P' -> bobbin wajib diawali '4'
    // Return null kalau valid, atau pesan error.
    // =====================================================
    private function validateBobbinPrefixAgainstBox(string $boxNo, string $bobbin): ?string
    {
        if (strlen($boxNo) < 2 || $bobbin === '') {
            return null;
        }

        $boxType   = strtoupper($boxNo[1]);
        $firstChar = substr($bobbin, 0, 1);

        if ($boxType === 'F' && $firstChar !== '3') {
            return "❌ Tracking Box ini khusus untuk bobbin FDY";
        }

        if ($boxType === 'P' && $firstChar !== '4') {
            return "❌ Tracking Box ini khusus untuk bobbin POY";
        }

        return null;
    }

    // =====================================================
    // CEK HOLD + REASON
    // =====================================================

    /**
     * Cek HOLD aktif beserta REASON-nya. Return null kalau tidak di-HOLD.
     * Satu bobbin bisa punya beberapa baris HOLD (reason berbeda).
     * HOLD apa pun tetap memblokir, apa pun reason yang dipilih operator.
     */
    private function findActiveHold(
        string $merge,
        string $sys,
        string $position,
        ?string $endNo,
        string $jdate,
        string $doff
    ): ?array {
        $rows = DB::connection('oracle')
            ->table('XMF_ADVBAR_POY')
            ->select('HOLD_BY', 'REASON')
            ->where('HOLD_FLAG', 'Y')
            ->where('MERGE', $merge)
            ->where('SYS', $sys)
            ->where('POSITION', $position)
            ->where('ENDNO', $endNo)
            ->where('JDATE', $jdate)
            ->where('DOFF', $doff)
            ->get();

        if ($rows->isEmpty()) {
            return null;
        }

        $holdBy = $rows->map(function ($r) {
            return $this->rowValue($r, 'HOLD_BY');
        })->filter()->unique()->implode(', ');

        $reason = $rows->map(function ($r) {
            $v = trim((string) ($r->REASON ?? $r->reason ?? ''));

            return $v === '0' ? '' : $v;
        })->filter()->unique()->implode(', ');

        return [
            'hold_by'     => $holdBy !== '' ? $holdBy : 'UNKNOWN',
            'hold_reason' => $reason !== '' ? $reason : '-',
        ];
    }

    // =====================================================
    // RETRY KALAU KONEKSI ORACLE PUTUS
    // =====================================================
    private function safeInsertWithRetry(callable $callback, int $maxRetries = 2, int $delayMs = 200)
    {
        $attempt = 0;
        while (true) {
            try {
                return $callback();
            } catch (\Throwable $e) {
                $message = $e->getMessage();

                $isConnectionLost =
                    stripos($message, 'ORA-03113') !== false ||
                    stripos($message, 'ORA-03114') !== false ||
                    stripos($message, 'ORA-12541') !== false ||
                    stripos($message, 'ORA-02396') !== false ||
                    stripos($message, 'ORA-01012') !== false ||
                    stripos($message, 'could not find driver') !== false ||
                    stripos($message, 'server has gone away') !== false ||
                    stripos($message, 'invalid connection') !== false ||
                    stripos($message, 'connection refused') !== false;

                if ($isConnectionLost && $attempt < $maxRetries) {
                    $attempt++;

                    Log::warning("Koneksi Oracle terputus, reconnect & retry percobaan ke-{$attempt}", [
                        'rid'   => request()->attributes->get('rid'),
                        'error' => $message,
                    ]);

                    try {
                        DB::connection('oracle')->disconnect();
                    } catch (\Throwable $ignore) {
                        //
                    }

                    DB::purge('oracle');

                    usleep($delayMs * 1000);
                    continue;
                }

                throw $e;
            }
        }
    }

    /**
     * @OA\Get(
     *     path="/api/poy-transactions-cp3/test-connection",
     *     tags={"PoyTransactionBaru"},
     *     summary="Test connection to POY Transactions API",
     *     @OA\Response(response=200, description="Connection successful"),
     *     @OA\Response(response=500, description="Connection failed")
     * )
     */
    public function testConnection(Request $request)
    {
        try {
            return response()->json([
                'status'  => 'success',
                'message' => 'API connection successful',
                'code'    => 200,
            ], 200);
        } catch (\Throwable $e) {
            return response()->json([
                'status'  => 'error',
                'message' => 'API connection failed',
                'code'    => 500,
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * @OA\Get(
     *     path="/api/poy-transactions-cp3/merge",
     *     tags={"PoyTransactionBaru"},
     *     summary="Get list of MERGE codes",
     *     @OA\Parameter(name="box_no", in="query", required=false, @OA\Schema(type="string")),
     *     @OA\Response(response=200, description="List of merge codes"),
     *     @OA\Response(response=500, description="Server error")
     * )
     *
     * Per-box (dipakai FE saat scan) = LIVE tanpa cache.
     * Tanpa box_no = boleh cache pendek.
     */
    public function getMerge(Request $request)
    {
        return $this->logRequestResponse(function () use ($request) {
            $boxNo = strtoupper(trim((string) $request->query('box_no', '')));

            $fetch = function () use ($boxNo) {
                return $this->safeInsertWithRetry(function () use ($boxNo) {
                    $query = DB::connection('oracle')
                        ->table('XMF_TX_POY')
                        ->select('MERGE')
                        ->distinct()
                        ->orderBy('MERGE', 'asc');

                    if ($boxNo !== '') {
                        $query->where('BOXNO', $boxNo);
                    }

                    return $query->get();
                });
            };

            if ($boxNo !== '') {
                return $this->noCacheJson(['merge_data' => $fetch()]);
            }

            $mergeData = Cache::remember(
                'merge_data_all',
                env('POY_CACHE_SECONDS', 3),
                $fetch
            );

            return $this->noCacheJson(['merge_data' => $mergeData]);
        }, $request);
    }

    /**
     * @OA\Get(
     *     path="/api/poy-transactions-cp3",
     *     tags={"PoyTransactionBaru"},
     *     summary="Get list of POY transactions with pagination",
     *     @OA\Parameter(name="page", in="query", @OA\Schema(type="integer")),
     *     @OA\Parameter(name="per_page", in="query", @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="List of transactions"),
     *     @OA\Response(response=500, description="Server error")
     * )
     */
    public function index(Request $request)
    {
        return $this->logRequestResponse(function () use ($request) {
            $perPage = $request->input('per_page', 5);
            $page = $request->input('page', 1);
            $cacheKey = "poy_transactions_page_{$page}_per_{$perPage}";
            $cacheSeconds = env('POY_CACHE_SECONDS', 3);

            $data = Cache::remember($cacheKey, $cacheSeconds, function () use ($perPage) {
                return $this->safeInsertWithRetry(function () use ($perPage) {
                    return DB::connection('oracle')
                        ->table('XMF_TX_POY')
                        ->orderBy('CREATEDAT', 'desc')
                        ->paginate($perPage);
                });
            });

            return response()->json([
                'current_page'  => $data->currentPage(),
                'per_page'      => $data->perPage(),
                'total'         => $data->total(),
                'from'          => $data->firstItem(),
                'to'            => $data->lastItem(),
                'data'          => $data->items(),
                'next_page_url' => $data->nextPageUrl(),
                'prev_page_url' => $data->previousPageUrl(),
            ]);
        }, $request);
    }

    /**
     * @OA\Get(
     *     path="/api/poy-transactions-cp3/count",
     *     tags={"PoyTransactionBaru"},
     *     summary="Get total bobbin count in a tracking box",
     *     @OA\Parameter(name="box_no", in="query", required=true, @OA\Schema(type="string")),
     *     @OA\Response(response=200, description="Total bobbin in box"),
     *     @OA\Response(response=500, description="Server error")
     * )
     *
     * TANPA CACHE: angka ini dipakai FE untuk menentukan box penuh,
     * jadi harus selalu sama dengan isi DB.
     */
    public function count(Request $request)
    {
        return $this->logRequestResponse(function () use ($request) {
            $boxNo = strtoupper(trim((string) $request->query('box_no', '')));
            if ($boxNo === '') {
                return $this->noCacheJson(['total' => 0]);
            }

            $count = $this->safeInsertWithRetry(function () use ($boxNo) {
                return DB::connection('oracle')
                    ->table('XMF_TX_POY')
                    ->where('BOXNO', $boxNo)
                    ->count();
            });

            return $this->noCacheJson(['total' => (int) $count]);
        }, $request);
    }

    // =====================================================
    // SESSION PACKING (dipakai bersama oleh SEMUA device)
    //
    // Marker sesi per box disimpan di cache server (bukan di HP),
    // jadi kalau device A keluar dari halaman sebelum box selesai,
    // device B/C/dst yang scan box yang sama juga kena "Sesi Terputus"
    // selama datanya masih ada di server.
    //
    // CATATAN: CACHE_DRIVER harus yang dibagi antar request
    // (file / redis / database), BUKAN 'array'.
    // =====================================================

    /**
     * @OA\Get(
     *     path="/api/poy-transactions-cp3/session",
     *     tags={"PoyTransactionBaru"},
     *     summary="Cek marker sesi packing sebuah box",
     *     @OA\Parameter(name="box_no", in="query", required=true, @OA\Schema(type="string")),
     *     @OA\Response(response=200, description="Status sesi box")
     * )
     */
    public function getSession(Request $request)
    {
        return $this->logRequestResponse(function () use ($request) {
            $boxNo = strtoupper(trim((string) $request->query('box_no', '')));
            $s = $boxNo !== '' ? Cache::get($this->sessionKey($boxNo)) : null;

            return $this->noCacheJson([
                'exists'     => $s !== null,
                'session_id' => $s['session_id'] ?? null,
                'baseline'   => (int) ($s['baseline'] ?? 0),
            ]);
        }, $request);
    }

    /**
     * @OA\Post(
     *     path="/api/poy-transactions-cp3/session",
     *     tags={"PoyTransactionBaru"},
     *     summary="Tandai sesi packing aktif untuk sebuah box",
     *     @OA\Response(response=200, description="Sesi ditandai"),
     *     @OA\Response(response=409, description="Box sedang dipakai sesi lain")
     * )
     */
    public function startSession(Request $request)
    {
        return $this->logRequestResponse(function () use ($request) {
            $v = $request->validate([
                'box_no'     => 'required|string',
                'session_id' => 'required|string',
                'baseline'   => 'required|integer|min:0',
            ]);

            $boxNo = strtoupper(trim($v['box_no']));
            $key   = $this->sessionKey($boxNo);

            // Cache::add atomik: hanya satu device yang berhasil memegang sesi.
            $created = Cache::add($key, [
                'session_id' => $v['session_id'],
                'baseline'   => (int) $v['baseline'],
                'started_at' => now()->toDateTimeString(),
            ], now()->addDays(7));

            if (!$created) {
                $s = Cache::get($key);

                if (($s['session_id'] ?? null) !== $v['session_id']) {
                    return $this->noCacheJson([
                        'success' => false,
                        'message' => 'Box sedang dipakai sesi lain',
                    ], 409);
                }
            }

            return $this->noCacheJson(['success' => true]);
        }, $request);
    }

    /**
     * @OA\Post(
     *     path="/api/poy-transactions-cp3/session/end",
     *     tags={"PoyTransactionBaru"},
     *     summary="Akhiri / bersihkan marker sesi packing sebuah box",
     *     @OA\Response(response=200, description="Sesi diakhiri")
     * )
     */
    public function endSession(Request $request)
    {
        return $this->logRequestResponse(function () use ($request) {
            $boxNo = strtoupper(trim((string) $request->input('box_no', '')));
            $sid   = (string) $request->input('session_id', '');
            $force = filter_var($request->input('force', false), FILTER_VALIDATE_BOOLEAN);

            if ($boxNo !== '') {
                $key = $this->sessionKey($boxNo);
                $s   = Cache::get($key);

                // Hanya pemilik sesi yang boleh mengakhiri, kecuali force.
                if ($s && ($force || ($s['session_id'] ?? null) === $sid)) {
                    Cache::forget($key);
                }
            }

            return $this->noCacheJson(['success' => true]);
        }, $request);
    }

    /**
     * @OA\Get(
     *     path="/api/poy-transactions-cp3/boxes",
     *     tags={"PoyTransactionBaru"},
     *     summary="Get tracking box data",
     *     description="Menampilkan data box berdasarkan nomor box, termasuk informasi GRADE, MOCKNO, dan MERGE.",
     *     @OA\Parameter(
     *         name="box_no",
     *         in="query",
     *         required=true,
     *         description="Nomor box yang ingin diperiksa",
     *         @OA\Schema(type="string", example="3D25166027")
     *     ),
     *     @OA\Response(response=200, description="Data box ditemukan"),
     *     @OA\Response(response=422, description="Validation error"),
     *     @OA\Response(response=500, description="Server error")
     * )
     */
    public function getTrackingBox(Request $request)
    {
        return $this->logRequestResponse(function () use ($request) {

            $boxNo = strtoupper(trim($request->query('box_no', '')));
            if ($boxNo === '') {
                return response()->json([
                    'error'   => 'Validation error',
                    'details' => ['box_no' => ['Nomor box wajib diisi']]
                ], 422);
            }

            $cacheKey = 'tracking_box_' . str_replace(' ', '', $boxNo);
            if ($cached = Cache::get($cacheKey)) {
                return $this->noCacheJson($cached, 200);
            }

            $cleanBoxNo = str_replace(' ', '', $boxNo);

            $boxDetail = $this->safeInsertWithRetry(function () use ($cleanBoxNo) {
                $sql = "
                    SELECT /*+ INDEX(XMF_TX_POY) FIRST_ROWS(1) */
                        BOXNO,
                        GRADE,
                        MOCKNO,
                        MERGE
                    FROM XMF_TX_POY
                    WHERE BOXNO = :boxno
                      AND BOXNO NOT LIKE '%-%'
                      AND GRADE NOT LIKE '%-%'
                      AND ROWNUM = 1
                ";

                $detail = DB::connection('oracle')
                    ->selectOne($sql, ['boxno' => $cleanBoxNo]);

                if (!$detail) {
                    // Awalan saja (tanpa % di depan) supaya bisa memakai index
                    // dan tidak menyisir seluruh tabel.
                    $fallbackSql = "
                        SELECT /*+ INDEX(XMF_TX_POY) FIRST_ROWS(1) */
                            BOXNO,
                            GRADE,
                            MOCKNO,
                            MERGE
                        FROM XMF_TX_POY
                        WHERE BOXNO LIKE :likebox
                          AND ROWNUM <= 1
                    ";

                    $detail = DB::connection('oracle')
                        ->selectOne($fallbackSql, [
                            'likebox' => "{$cleanBoxNo}%"
                        ]);
                }

                return $detail;
            });

            if ($boxDetail) {
                $response = [
                    'status' => 'success',
                    'data' => [
                        'BOXNO'  => strtoupper($boxDetail->boxno),
                        'GRADE'  => strtoupper($boxDetail->grade),
                        'MOCKNO' => $boxDetail->mockno,
                        'MERGE'  => $boxDetail->merge,
                    ]
                ];

                // Hanya cache kalau box ditemukan. Hasil "empty" tidak
                // di-cache, supaya box yang baru terisi tidak dianggap
                // kosong selama 1 menit.
                Cache::put($cacheKey, $response, now()->addMinutes(1));
            } else {
                $response = [
                    'status'  => 'empty',
                    'message' => "Box {$boxNo} tidak ditemukan.",
                    'data'    => null
                ];
            }

            return $this->noCacheJson($response, 200);

        }, $request);
    }

    /**
     * @OA\Post(
     *      path="/api/poy-transactions-cp3-fastbaru",
     *      tags={"PoyTransactionBaru"},
     *      summary="Insert new Packing Data for POY",
     *      @OA\RequestBody(
     *          required=true,
     *          @OA\MediaType(
     *              mediaType="application/json",
     *              @OA\Schema(
     *                  required={"tracking_box_no", "qty", "grade", "bobbin"},
     *                  @OA\Property(property="tracking_box_no", type="string", example="BX001"),
     *                  @OA\Property(property="qty", type="integer", example=6),
     *                  @OA\Property(property="grade", type="string", enum={"AL","AM","AE","A","WS","SS","CL","CB","JL"}),
     *                  @OA\Property(property="prob", type="string", example="Broken Filament"),
     *                  @OA\Property(property="bobbin", type="string", example="4347401610040101010")
     *              )
     *          )
     *      ),
     *      @OA\Response(response=200, description="Data diterima, disimpan"),
     *      @OA\Response(response=422, description="Validasi atau aturan bisnis gagal")
     * )
     *
     * CATATAN: storefastbaru HANYA menerima MERGE 6 digit (bobbin 19 digit).
     * ENDNO (posisi 11, 2 digit, 01-12 -> A-L) ikut disimpan saat INSERT / UPDATE.
     *
     * Logika:
     *  1) Bobbin belum ada di tabel                       -> INSERT baru
     *  2) Bobbin ada, BOXNO NULL & TROLLYNO NULL (downgrade) -> UPDATE (isi BOXNO, MOCKNO, TROLLYNO = 1)
     *     - grade harus sama dengan grade downgrade, kalau beda  -> GRADE_MISMATCH_DOWNGRADE
     *     - reason harus sama dengan reason downgrade (kalau downgrade
     *       punya reason), kalau beda -> REASON_MISMATCH_DOWNGRADE
     *  3) Bobbin ada, BOXNO NULL tapi TROLLYNO terisi (trolley) -> ditolak (IN_TROLLEY, pakai reprocess)
     *  4) Bobbin ada, BOXNO sudah terisi                  -> ditolak (duplicate)
     */
    public function storefastbaru(Request $request)
    {
        return $this->logRequestResponse(function () use ($request) {

            $gradeNeedProb = ['SS', 'JL', 'CL', 'CB', 'WS'];

            $rules = [
                'tracking_box_no' => 'required|string',
                'qty'             => 'required|integer|min:6',
                'grade'           => 'required|string|in:AL,AM,AE,A,WS,SS,CL,CB,JL',
                // Panjang bobbin (19) dicek oleh parseBobbin() supaya
                // responsenya seragam (ada 'code' BOBBIN_FORMAT).
                'bobbin'          => 'required|string',
            ];

            $rules['prob'] = in_array(strtoupper((string) $request->grade), $gradeNeedProb)
                ? 'required|string'
                : 'nullable|string';

            $validated = $request->validate($rules, [
                'prob.required' => "❌ Reason wajib untuk grade {$request->grade}",
            ]);

            $bobbin = strtoupper(trim($validated['bobbin']));
            $grade  = strtoupper(trim($validated['grade']));
            $boxNo  = strtoupper(trim($validated['tracking_box_no']));
            $qty    = (int) $validated['qty'];
            $prob   = $validated['prob'] ?? null;

            // Konteks log: ikut ke baris log hasil request ini
            $ctx = [
                'rid'    => $request->attributes->get('rid'),
                'ep'     => 'storefastbaru',
                'bobbin' => $bobbin,
                'len'    => strlen($bobbin),
                'box'    => $boxNo,
                'grade'  => $grade,
                'qty'    => $qty,
            ];

            // 1) Format Tracking Box No
            if (!$this->isValidBoxFormat($boxNo)) {
                return $this->reject('BOX_FORMAT', '❌ Format Tracking Box No salah', $ctx);
            }

            // 2) Prefix bobbin sesuai tipe box
            $prefixError = $this->validateBobbinPrefixAgainstBox($boxNo, $bobbin);
            if ($prefixError !== null) {
                return $this->reject('BOBBIN_PREFIX', $prefixError, $ctx + [
                    'box_type'     => $boxNo[1],
                    'bobbin_first' => $bobbin[0] ?? null,
                ]);
            }

            // 3) Format & parsing bobbin (storefastbaru: MERGE wajib 6 digit)
            $parsed = $this->parseBobbin($bobbin);
            if ($parsed === null) {
                return $this->reject(
                    'BOBBIN_FORMAT',
                    '❌ Format Bobbin tidak valid (harus 19 digit angka, MERGE 6 digit)',
                    $ctx
                );
            }

            ['merge' => $merge, 'sys' => $sys, 'position' => $position,
             'jdate' => $jdate, 'doff' => $doff] = $parsed;

            // ENDNO (A-L) dari posisi 11, 2 digit
            $endNo = $parsed['endno'];

            $ctx += $parsed;

            // 4) JDATE (julian date) harus 001-366
            if ((int) $jdate < 1 || (int) $jdate > 366) {
                return $this->reject('INVALID_JDATE', "❌ Bobbin tidak valid (JDATE {$jdate})", $ctx);
            }

            try {
                $result = $this->safeInsertWithRetry(function () use (
                    $bobbin, $grade, $boxNo, $qty, $prob,
                    $merge, $sys, $position, $jdate, $doff, $endNo, $gradeNeedProb, $ctx
                ) {
                    return DB::connection('oracle')->transaction(function () use (
                        $bobbin, $grade, $boxNo, $qty, $prob,
                        $merge, $sys, $position, $jdate, $doff, $endNo, $gradeNeedProb, $ctx
                    ) {

                        // Cek apakah bobbin sudah ada di tabel (Box, Trolley, atau hasil Downgrade).
                        $existing = DB::connection('oracle')
                            ->table('XMF_TX_POY')
                            ->where('BOBINNO', $bobbin)
                            ->lockForUpdate()
                            ->first();

                        $pendingDowngrade = false;
                        $downgradeReason  = null;
                        $downgradeGrade   = '';

                        if ($existing) {
                            if ($this->isPendingDowngrade($existing)) {
                                // Downgrade murni: BOXNO NULL & TROLLYNO NULL.
                                // Boleh lanjut sebagai UPDATE, asal grade DAN reason-nya sama.
                                $pendingDowngrade = true;
                                $downgradeGrade   = $this->rowValue($existing, 'GRADE');

                                // Reason yang dipilih saat scan box
                                $inputReason = in_array($grade, $gradeNeedProb) ? (string) $prob : '0';

                                // Cek 1: Grade (di awal)
                                if ($downgradeGrade !== '' && $downgradeGrade !== $grade) {
                                    return [
                                        'response' => $this->reject(
                                            'GRADE_MISMATCH_DOWNGRADE',
                                            "❌ Downgrade Oleh PC/QC (downgrade: {$downgradeGrade}, dipilih: {$grade}). Pilih grade {$downgradeGrade}",
                                            $ctx + ['downgrade_grade' => $downgradeGrade]
                                        ),
                                        'boxNo' => null,
                                    ];
                                }

                                // Cek 2: Reason (di awal, setelah Grade)
                                $downgradeReasonDiff = $this->downgradeReasonMismatch($existing, $inputReason);
                                if ($downgradeReasonDiff !== null) {
                                    $picked = trim($inputReason) !== '' ? $inputReason : '-';

                                    return [
                                        'response' => $this->reject(
                                            'REASON_MISMATCH_DOWNGRADE',
                                            "❌ Reason tidak sesuai downgrade sebelumnya (downgrade: {$downgradeReasonDiff}, dipilih: {$picked}). Pilih reason {$downgradeReasonDiff}",
                                            $ctx + [
                                                'downgrade_reason' => $downgradeReasonDiff,
                                                'input_reason'     => $inputReason,
                                            ]
                                        ),
                                        'boxNo' => null,
                                    ];
                                }

                                $downgradeReason = $this->resolveDowngradeReason($existing, $inputReason);
                            } elseif ($this->isInTrolley($existing)) {
                                // BOXNO NULL tapi TROLLYNO terisi -> masih di trolley,
                                // bukan downgrade. Scan biasa tidak boleh memindahkan,
                                // harus lewat reprocess.
                                $trolley = $this->rowValue($existing, 'TROLLYNO');

                                return [
                                    'response' => $this->reject(
                                        'IN_TROLLEY',
                                        "❌ Bobbin masih di trolley {$trolley}, gunakan menu reprocess",
                                        $ctx + ['trolley' => $trolley]
                                    ),
                                    'boxNo' => null,
                                ];
                            } else {
                                // Sudah masuk box. Dibedakan: di box INI (kemungkinan scan
                                // sebelumnya sebenarnya sukses tapi respons tidak sampai ke FE)
                                // vs di tempat lain.
                                $existingBox = $this->rowValue($existing, 'BOXNO');
                                $sameBox     = ($existingBox === $boxNo);

                                return [
                                    'response' => $this->reject(
                                        $sameBox ? 'DUPLICATE_SAME_BOX' : 'DUPLICATE_OTHER',
                                        $sameBox
                                            ? '❌ Bobbin sudah tersimpan di box ini'
                                            : '❌ Bobbin sudah pernah discan',
                                        $ctx + ['existing_box' => $existingBox]
                                    ),
                                    'boxNo' => null,
                                ];
                            }
                        }

                        // Cek HOLD (termasuk ENDNO) + REASON
                        $hold = $this->findActiveHold($merge, $sys, $position, $endNo, $jdate, $doff);

                        if ($hold) {
                            return [
                                'response' => $this->reject(
                                    'HOLD',
                                    "❌ Bobbin ini sedang di-HOLD oleh {$hold['hold_by']} (reason: {$hold['hold_reason']}), tidak bisa discan.",
                                    $ctx + $hold
                                ),
                                'boxNo' => null,
                            ];
                        }

                        // Cek merge & kapasitas box
                        $rowsInBox = DB::connection('oracle')
                            ->table('XMF_TX_POY')
                            ->where('BOXNO', $boxNo)
                            ->lockForUpdate()
                            ->get();

                        $existingMerge = $rowsInBox->isNotEmpty()
                            ? trim($rowsInBox->first()->MERGE ?? $rowsInBox->first()->merge ?? '')
                            : null;

                        if (!empty($existingMerge) && $existingMerge !== $merge) {
                            return [
                                'response' => $this->reject(
                                    'MERGE_MISMATCH',
                                    '❌ Merge tidak sesuai dengan box',
                                    $ctx + ['box_merge' => $existingMerge, 'bobbin_merge' => $merge]
                                ),
                                'boxNo' => null,
                            ];
                        }

                        // Oracle mengembalikan nama kolom huruf kecil (statusbobin),
                        // jadi cek dua-duanya.
                        $count = $rowsInBox->filter(function ($row) {
                            return (string) ($row->STATUSBOBIN ?? $row->statusbobin ?? '') === '1';
                        })->count();

                        if ($count >= $qty) {
                            return [
                                'response' => $this->reject(
                                    'BOX_FULL',
                                    "📦 Box sudah penuh ({$count}/{$qty})",
                                    $ctx + ['count' => $count]
                                ),
                                'boxNo' => null,
                            ];
                        }

                        if ($pendingDowngrade) {
                            // UPDATE baris downgrade: isi data box. Grade, merge, sys,
                            // position, jdate, doff dari downgrade tidak diubah.
                            // TROLLYNO di-set 1 saat bobbin masuk box.
                            DB::connection('oracle')
                                ->table('XMF_TX_POY')
                                ->where('BOBINNO', $bobbin)
                                ->update([
                                    'TROLLYNO'     => 1,
                                    'BOXNO'        => $boxNo,
                                    'MOCKNO'       => $qty,
                                    'ENDNO'        => $endNo,
                                    'STATUSBOBIN'  => '1',
                                    'REASON'       => $downgradeReason,
                                    'TRANSFERDATE' => strtoupper(date('d-M-y')),
                                    'MODIFIEDAT'   => now(),
                                    'CARTON_NUMBER' => null,
                                ]);
                        } else {
                            DB::connection('oracle')
                                ->table('XMF_TX_POY')
                                ->insert([
                                    'TROLLYNO'     => 1,
                                    'BOBINNO'      => $bobbin,
                                    'MERGE'        => $merge,
                                    'SYS'          => $sys,
                                    'POSITION'     => $position,
                                    'ENDNO'        => $endNo,
                                    'JDATE'        => $jdate,
                                    'DOFF'         => $doff,
                                    'GRADE'        => $grade,
                                    'REASON'       => in_array($grade, $gradeNeedProb) ? $prob : '0',
                                    'BOXNO'        => $boxNo,
                                    'MOCKNO'       => $qty,
                                    'STATUSBOBIN'  => '1',
                                    'TRANSFERDATE' => strtoupper(date('d-M-y')),
                                    'CREATEDAT'    => now(),
                                    'MODIFIEDAT'   => now(),
                                ]);
                        }

                        // Bersihkan cache TEPAT setelah commit (bukan sesudah response).
                        $this->forgetBoxCacheAfterCommit($boxNo);

                        Log::info($pendingDowngrade ? 'SCAN OK [UPDATE]' : 'SCAN OK [INSERT]', $ctx + [
                            'count_before' => $count,
                            'downgrade'    => $pendingDowngrade,
                            'ms'           => $this->elapsedMs(),
                        ]);

                        return [
                            'response' => response()->json([
                                'success'   => true,
                                'action'    => $pendingDowngrade ? 'update' : 'insert',
                                'downgrade' => $pendingDowngrade,
                                'message'   => $pendingDowngrade
                                    ? '✅ Bobbin downgrade masuk ke box'
                                    : '✅ Insert sukses',
                                // Total pasti dari DB (termasuk bobbin ini)
                                'total'     => $rowsInBox->count() + 1,
                            ]),
                            'boxNo' => $boxNo,
                        ];
                    });
                });
            } catch (\Throwable $e) {
                // ORA-00001: double scan / scan bersamaan -> tolak, bukan SERVER ERROR
                if ($this->isUniqueViolation($e)) {
                    return $this->handleUniqueViolation($e, $bobbin, $boxNo, $ctx);
                }

                throw $e;
            }

            // Pengaman tambahan (setelah transaksi selesai)
            if (!empty($result['boxNo'])) {
                $this->forgetBoxCache($result['boxNo']);
            }

            return $result['response'];

        }, $request);
    }

    /**
     * @OA\Post(
     *      path="/api/poy-transactions-cp3-reprocess-fast-adv",
     *      tags={"PoyTransactionBaru"},
     *      summary="Fast Reprocess Advanced (Optimized & Fast)",
     *      @OA\RequestBody(
     *          required=true,
     *          @OA\MediaType(
     *              mediaType="application/json",
     *              @OA\Schema(
     *                  required={"tracking_box_no", "qty", "grade", "bobbin"},
     *                  @OA\Property(property="tracking_box_no", type="string", example="3D25166027"),
     *                  @OA\Property(property="qty", type="integer", example=6),
     *                  @OA\Property(property="grade", type="string", enum={"AL","AM","AE","A","WS","SS","CL","CB","JL"}),
     *                  @OA\Property(property="prob", type="string", example="Broken Filament"),
     *                  @OA\Property(property="bobbin", type="string", example="4364000501015259015")
     *              )
     *          )
     *      ),
     *      @OA\Response(response=200, description="Insert baru ATAU Reprocess (update box lama -> box baru) sukses"),
     *      @OA\Response(response=422, description="Validation error")
     * )
     *
     * Logika:
     *  0) Bobbin di-HOLD (termasuk cocok ENDNO)      -> ditolak (dicek paling awal)
     *  1) Bobbin belum ada di tabel                  -> INSERT baru
     *  2) Bobbin sudah ada, BOXNO sama               -> ditolak (duplicate scan)
     *  3) Bobbin sudah ada, BOXNO beda               -> REPROCESS (UPDATE ke box baru)
     *  4) Bobbin ada, BOXNO NULL & TROLLYNO NULL     -> downgrade masuk box (UPDATE),
     *                                                   grade DAN reason harus sama dengan downgrade
     *  5) Bobbin ada, BOXNO NULL, TROLLYNO terisi    -> bobbin trolley masuk box (UPDATE),
     *                                                   TANPA cek grade/reason downgrade
     * HANYA menerima MERGE 6 digit (bobbin 19 digit).
     * Setiap UPDATE ke box, TROLLYNO di-set 1.
     * ENDNO (posisi 11, 2 digit, 01-12 -> A-L) ikut disimpan saat INSERT / UPDATE.
     */
    public function reprocessFastAdvanced(Request $request)
    {
        return $this->logRequestResponse(function () use ($request) {

            $gradeNeedProb = ['SS', 'JL', 'CL', 'CB', 'WS'];

            $validated = $request->validate([
                'tracking_box_no' => 'required|string',
                'qty'             => 'required|integer|min:6',
                'grade'           => 'required|string|in:AL,AM,AE,A,WS,SS,CL,CB,JL',
                // Panjang bobbin dicek oleh parseBobbin() (code BOBBIN_FORMAT)
                'bobbin'          => 'required|string',
                'prob'            => in_array(strtoupper((string) $request->grade), $gradeNeedProb)
                                    ? 'required|string'
                                    : 'nullable|string',
            ], [
                'prob.required' => "❌ Reason wajib untuk grade {$request->grade}",
            ]);

            $bobbin = strtoupper(trim($validated['bobbin']));
            $grade  = strtoupper(trim($validated['grade']));
            $boxNo  = strtoupper(trim($validated['tracking_box_no']));
            $qty    = (int) $validated['qty'];
            $prob   = $validated['prob'] ?? null;

            $ctx = [
                'rid'    => $request->attributes->get('rid'),
                'ep'     => 'reprocessFastAdvanced',
                'bobbin' => $bobbin,
                'len'    => strlen($bobbin),
                'box'    => $boxNo,
                'grade'  => $grade,
                'qty'    => $qty,
            ];

            // 1) Format Tracking Box No
            if (!$this->isValidBoxFormat($boxNo)) {
                return $this->reject('BOX_FORMAT', '❌ Format Tracking Box No salah', $ctx);
            }

            // 2) Prefix bobbin sesuai tipe box
            $prefixError = $this->validateBobbinPrefixAgainstBox($boxNo, $bobbin);
            if ($prefixError !== null) {
                return $this->reject('BOBBIN_PREFIX', $prefixError, $ctx + [
                    'box_type'     => $boxNo[1],
                    'bobbin_first' => $bobbin[0] ?? null,
                ]);
            }

            // 3) Format & parsing bobbin (reprocess: MERGE wajib 6 digit)
            $parsed = $this->parseBobbin($bobbin);
            if ($parsed === null) {
                return $this->reject(
                    'BOBBIN_FORMAT',
                    '❌ Format Bobbin tidak valid (harus 19 digit angka, MERGE 6 digit)',
                    $ctx
                );
            }

            ['merge' => $merge, 'sys' => $sys, 'position' => $position,
             'jdate' => $jdate, 'doff' => $doff] = $parsed;

            // ENDNO (A-L) dari posisi 11, 2 digit
            $endNo = $parsed['endno'];

            $ctx += $parsed;

            // 4) JDATE (julian date) harus 001-366
            if ((int) $jdate < 1 || (int) $jdate > 366) {
                return $this->reject('INVALID_JDATE', "❌ Bobbin tidak valid (JDATE {$jdate})", $ctx);
            }

            $reason = in_array($grade, $gradeNeedProb) ? $prob : '0';

            // Precheck HOLD (termasuk ENDNO) + REASON
            $hold = $this->safeInsertWithRetry(function () use ($merge, $sys, $position, $endNo, $jdate, $doff) {
                return $this->findActiveHold($merge, $sys, $position, $endNo, $jdate, $doff);
            });

            if ($hold) {
                return $this->reject(
                    'HOLD',
                    "❌ Tidak bisa reprocess, bobbin sedang di-HOLD oleh {$hold['hold_by']} (reason: {$hold['hold_reason']})",
                    $ctx + $hold
                );
            }

            // Diisi di dalam transaksi kalau ini reprocess (pindah box),
            // supaya cache box ASAL ikut dibersihkan.
            $movedFromBoxNo = null;

            try {
                $response = $this->safeInsertWithRetry(function () use (
                    $bobbin, $boxNo, $qty, $grade, $merge,
                    $sys, $position, $jdate, $doff, $endNo, $reason, $ctx, &$movedFromBoxNo
                ) {
                    return DB::connection('oracle')->transaction(function () use (
                        $bobbin, $boxNo, $qty, $grade, $merge,
                        $sys, $position, $jdate, $doff, $endNo, $reason, $ctx, &$movedFromBoxNo
                    ) {

                        // Lock baris existing bobbin ini (di box mana pun)
                        $existingBobbin = DB::connection('oracle')
                            ->table('XMF_TX_POY')
                            ->where('BOBINNO', $bobbin)
                            ->lockForUpdate()
                            ->first();

                        $existingBoxNo = $existingBobbin
                            ? $this->rowValue($existingBobbin, 'BOXNO')
                            : null;

                        // Downgrade murni: BOXNO & TROLLYNO sama-sama NULL
                        $isPendingDowngrade = $existingBobbin && $this->isPendingDowngrade($existingBobbin);

                        // Bobbin masih di trolley: BOXNO NULL tapi TROLLYNO terisi
                        $isFromTrolley = $existingBobbin && $this->isInTrolley($existingBobbin);
                        $fromTrolleyNo = $isFromTrolley ? $this->rowValue($existingBobbin, 'TROLLYNO') : null;

                        $finalReason = $reason;

                        // Cek grade/reason HANYA untuk downgrade murni,
                        // bobbin trolley tidak kena cek ini.
                        if ($isPendingDowngrade) {
                            $downgradeGrade = $this->rowValue($existingBobbin, 'GRADE');

                            // Cek 1: Grade (di awal)
                            if ($downgradeGrade !== '' && $downgradeGrade !== $grade) {
                                return $this->reject(
                                    'GRADE_MISMATCH_DOWNGRADE',
                                    "❌ Downgrade Oleh PC/QC (downgrade: {$downgradeGrade}, dipilih: {$grade}). Pilih grade {$downgradeGrade}",
                                    $ctx + ['downgrade_grade' => $downgradeGrade]
                                );
                            }

                            // Cek 2: Reason (di awal, setelah Grade)
                            $downgradeReasonDiff = $this->downgradeReasonMismatch($existingBobbin, (string) $reason);
                            if ($downgradeReasonDiff !== null) {
                                $picked = trim((string) $reason) !== '' ? $reason : '-';

                                return $this->reject(
                                    'REASON_MISMATCH_DOWNGRADE',
                                    "❌ Reason tidak sesuai downgrade sebelumnya (downgrade: {$downgradeReasonDiff}, dipilih: {$picked}). Pilih reason {$downgradeReasonDiff}",
                                    $ctx + [
                                        'downgrade_reason' => $downgradeReasonDiff,
                                        'input_reason'     => (string) $reason,
                                    ]
                                );
                            }

                            // Reason dari downgrade dipertahankan
                            $finalReason = $this->resolveDowngradeReason($existingBobbin, (string) $reason);
                        }

                        // Bobbin sudah ada di box YANG SAMA -> duplicate scan asli
                        if ($existingBobbin && !$isPendingDowngrade && !$isFromTrolley && $existingBoxNo === $boxNo) {
                            return $this->reject(
                                'DUPLICATE_SAME_BOX',
                                '❌ Bobbin sudah pernah discan di box ini',
                                $ctx + ['existing_box' => $existingBoxNo]
                            );
                        }

                        // Lock baris di box TUJUAN untuk validasi merge & kapasitas
                        $rowsInBox = DB::connection('oracle')
                            ->table('XMF_TX_POY')
                            ->where('BOXNO', $boxNo)
                            ->lockForUpdate()
                            ->get();

                        $countInBox = $rowsInBox->count();

                        if ($rowsInBox->isNotEmpty()) {
                            $existingMerge = trim($rowsInBox->first()->MERGE ?? $rowsInBox->first()->merge ?? '');
                            if (!empty($existingMerge) && $existingMerge !== $merge) {
                                return $this->reject(
                                    'MERGE_MISMATCH',
                                    '❌ Merge tidak sesuai dengan box',
                                    $ctx + ['box_merge' => $existingMerge, 'bobbin_merge' => $merge]
                                );
                            }
                        }

                        if ($countInBox >= $qty) {
                            return $this->reject(
                                'BOX_FULL',
                                "❌ Box {$boxNo} sudah penuh ({$countInBox}/{$qty})",
                                $ctx + ['count' => $countInBox]
                            );
                        }

                        // Setelah bobbin ini masuk, total di box tujuan = isi sekarang + 1
                        // (berlaku untuk INSERT baru maupun pindah dari box lain,
                        // karena kasus "box yang sama" sudah ditolak di atas).
                        $totalAfter = $countInBox + 1;

                        if ($existingBobbin) {
                            // REPROCESS / DOWNGRADE / TROLLEY MASUK BOX: update baris yang sudah ada
                            DB::connection('oracle')
                                ->table('XMF_TX_POY')
                                ->where('BOBINNO', $bobbin)
                                ->update([
                                    'MERGE'         => $merge,
                                    'JDATE'         => $jdate,
                                    'SYS'           => $sys,
                                    'POSITION'      => $position,
                                    'ENDNO'         => $endNo,
                                    'DOFF'          => $doff,
                                    'GRADE'         => $grade,
                                    'BOXNO'         => $boxNo,
                                    'MOCKNO'        => $qty,
                                    'STATUSBOBIN'   => '1',
                                    'TRANSFERDATE'  => strtoupper(date('d-M-y')),
                                    'MODIFIEDAT'    => now(),
                                    'REASON'        => $finalReason,
                                    'CARTON_NUMBER' => null,
                                    'TROLLYNO'      => 1, // reset trolley jadi 1 saat bobbin dipindah ke box
                                    'NILAI_PROB'    => 0,
                                ]);

                            // Downgrade & trolley tidak punya box asal yang perlu dibersihkan
                            $noSourceBox    = $isPendingDowngrade || $isFromTrolley;
                            $movedFromBoxNo = $noSourceBox ? null : $existingBoxNo;

                            // Bersihkan cache box tujuan & box asal TEPAT setelah commit
                            $this->forgetBoxCacheAfterCommit(
                                $boxNo,
                                $noSourceBox ? '' : (string) $existingBoxNo
                            );

                            Log::info('SCAN OK [UPDATE]', $ctx + [
                                'from_box'     => $movedFromBoxNo,
                                'from_trolley' => $fromTrolleyNo,
                                'downgrade'    => $isPendingDowngrade,
                                'count_before' => $countInBox,
                                'ms'           => $this->elapsedMs(),
                            ]);

                            return response()->json([
                                'success'   => true,
                                'action'    => 'update',
                                'downgrade' => $isPendingDowngrade,
                                'message'   => $isPendingDowngrade
                                    ? '✅ Bobbin downgrade masuk ke box'
                                    : ($isFromTrolley
                                        ? "✅ Bobbin dari trolley {$fromTrolleyNo} masuk ke box"
                                        : "✅ Bobbin dipindahkan dari box {$existingBoxNo} ke {$boxNo}"),
                                'total'     => $totalAfter,
                            ], 200);
                        }

                        // INSERT baru: bobbin belum pernah ada di tabel
                        DB::connection('oracle')
                            ->table('XMF_TX_POY')
                            ->insert([
                                'BOBINNO'       => $bobbin,
                                'MERGE'         => $merge,
                                'JDATE'         => $jdate,
                                'SYS'           => $sys,
                                'POSITION'      => $position,
                                'ENDNO'         => $endNo,
                                'DOFF'          => $doff,
                                'GRADE'         => $grade,
                                'BOXNO'         => $boxNo,
                                'MOCKNO'        => $qty,
                                'STATUSBOBIN'   => '1',
                                'TRANSFERDATE'  => strtoupper(date('d-M-y')),
                                'CREATEDAT'     => now(),
                                'MODIFIEDAT'    => now(),
                                'REASON'        => $reason,
                                'TROLLYNO'      => 1,
                                'CARTON_NUMBER' => null,
                                'NILAI_PROB'    => 0,
                            ]);

                        // Bersihkan cache box tujuan TEPAT setelah commit
                        $this->forgetBoxCacheAfterCommit($boxNo);

                        Log::info('SCAN OK [INSERT]', $ctx + [
                            'count_before' => $countInBox,
                            'ms'           => $this->elapsedMs(),
                        ]);

                        return response()->json([
                            'success'   => true,
                            'action'    => 'insert',
                            'downgrade' => false,
                            'message'   => '✅ Insert berhasil',
                            'total'     => $totalAfter,
                        ], 200);
                    });
                });
            } catch (\Throwable $e) {
                // ORA-00001: double scan / scan bersamaan -> tolak, bukan SERVER ERROR
                if ($this->isUniqueViolation($e)) {
                    return $this->handleUniqueViolation($e, $bobbin, $boxNo, $ctx);
                }

                throw $e;
            }

            // Pengaman tambahan (setelah transaksi selesai):
            // bersihkan cache box tujuan (dan box asal kalau pindah box)
            $this->forgetBoxCache($boxNo);

            if ($movedFromBoxNo !== null) {
                $this->forgetBoxCache($movedFromBoxNo);
            }

            return $response;

        }, $request);
    }
}
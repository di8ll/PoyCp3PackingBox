<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class POYTransactionController extends Controller
{
    /**
     * Log request + response secara otomatis
     */
    private function logRequestResponse(callable $func, Request $request)
    {
        $context = [
            'method' => $request->method(),
            'uri'    => $request->fullUrl(),
        ];

        try {
            return $func();
        } catch (ValidationException $ve) {
            DB::rollBack();
            return response()->json([
                'error'   => 'Validation error',
                'details' => $ve->errors(),
            ], 422);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Server error', array_merge($context, [
                'exception' => $e->getMessage(),
                'trace'     => $e->getTraceAsString(),
            ]));
            return response()->json([
                'error'   => 'Server error',
                'details' => $e->getMessage(),
            ], 500);
        }
    }

  /**
 * @OA\Get(
 *     path="/api/poy-transactions/test-connection",
 *     tags={"PoyTransaction"},
 *     summary="Test connection to POY Transactions API",
 *     @OA\Response(response=200, description="Connection successful"),
 *     @OA\Response(response=500, description="Connection failed")
 * )
 */
public function testConnection(Request $request)
{
    try {
        // Bisa tambahkan cek database atau layanan lain kalau mau lebih realistis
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
     *     path="/api/poy-transactions/merge",
     *     tags={"PoyTransaction"},
     *     summary="Get list of MERGE codes",
     *     @OA\Parameter(name="box_no", in="query", required=false, @OA\Schema(type="string")),
     *     @OA\Response(response=200, description="List of merge codes"),
     *     @OA\Response(response=500, description="Server error")
     * )
     */
  public function getMerge(Request $request)
    {
        return $this->logRequestResponse(function () use ($request) {
            $boxNo = $request->query('box_no');
            $cacheKey = $boxNo ? "merge_data_box_{$boxNo}" : "merge_data_all";
            $cacheSeconds = env('POY_CACHE_SECONDS', 3);

            $mergeData = Cache::remember($cacheKey, $cacheSeconds, function () use ($boxNo) {
                $query = DB::connection('oracle')
                    ->table('XMF_TX_POY')
                    ->select('MERGE')
                    ->distinct()
                    ->orderBy('MERGE', 'asc');

                if ($boxNo) {
                    $query->where('BOXNO', $boxNo);
                }

                return $query->get();
            });

            return response()->json(['merge_data' => $mergeData]);
        }, $request);
    }

    /**
     * @OA\Get(
     *     path="/api/poy-transactions",
     *     tags={"PoyTransaction"},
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
                return DB::connection('oracle')
                    ->table('XMF_TX_POY')
                    ->orderBy('CREATEDAT', 'desc')
                    ->paginate($perPage);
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
     *     path="/api/poy-transactions/count",
     *     tags={"PoyTransaction"},
     *     summary="Get total bobbin count in a tracking box",
     *     @OA\Parameter(name="box_no", in="query", required=true, @OA\Schema(type="string")),
     *     @OA\Response(response=200, description="Total bobbin in box"),
     *     @OA\Response(response=500, description="Server error")
     * )
     */
    public function count(Request $request)
    {
        return $this->logRequestResponse(function () use ($request) {
            $boxNo = $request->query('box_no', '');
            if (empty($boxNo)) {
                return response()->json(['total' => 0]);
            }

            $cacheKey = "poy_transactions_count_box_{$boxNo}";
            $cacheSeconds = env('POY_CACHE_SECONDS', 3);

            $count = Cache::remember($cacheKey, $cacheSeconds, function () use ($boxNo) {
                return DB::connection('oracle')
                    ->table('XMF_TX_POY')
                    ->where('BOXNO', $boxNo)
                    ->count();
            });

            return response()->json(['total' => $count]);
        }, $request);
    }


   private function safeInsertWithRetry(callable $callback, int $maxRetries = 2, int $delayMs = 100)
    {
        $attempt = 0;
        while (true) {
            try {
                return $callback();
            } catch (\Throwable $e) {
                $message = $e->getMessage();
                if (
                    stripos($message, 'ORA-03113') !== false ||
                    stripos($message, 'ORA-03114') !== false ||
                    stripos($message, 'ORA-12541') !== false ||
                    stripos($message, 'could not find driver') !== false
                ) {
                    if ($attempt < $maxRetries) {
                        $attempt++;
                        usleep($delayMs * 1000);
                        Log::warning("DB insert retry attempt {$attempt}", ['error' => $message]);
                        continue;
                    }
                }
                throw $e;
            }
        }
    }

/**
 * @OA\Get(
 *     path="/api/poy-transactions/boxes",
 *     tags={"PoyTransaction"},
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
            return response()->json($cached, 200);
        }

        $cleanBoxNo = str_replace(' ', '', $boxNo);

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

        $boxDetail = DB::connection('oracle')
            ->selectOne($sql, ['boxno' => $cleanBoxNo]);

        // 🔁 Fallback jika tidak ketemu
        if (!$boxDetail) {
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

            $boxDetail = DB::connection('oracle')
                ->selectOne($fallbackSql, [
                    'likebox' => "%{$cleanBoxNo}%"
                ]);
        }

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
        } else {
            $response = [
                'status'  => 'empty',
                'message' => "Box {$boxNo} tidak ditemukan.",
                'data'    => null
            ];
        }

        Cache::put($cacheKey, $response, now()->addMinutes(1));

        return response()->json($response, 200);

    }, $request);
}


/**
 * @OA\Post(
 *     path="/api/poy-transactions-fast",
 *     operationId="coba",
 *     tags={"PoyTransaction"},
 *     summary="Insert new Packing Data for POY",
 *     @OA\RequestBody(
 *         required=true,
 *         @OA\MediaType(
 *             mediaType="application/x-www-form-urlencoded",
 *             @OA\Schema(
 *                 required={"tracking_box_no", "qty", "grade", "bobbin"},
 *                 @OA\Property(property="tracking_box_no", type="string", example="BX001"),
 *                 @OA\Property(property="qty", type="integer", example=6),
 *                 @OA\Property(property="grade", type="string", enum={"AL","AM","AE","A","WS","SS","CL","CB","JL"}),
 *                 @OA\Property(property="prob", type="string", example="Broken Filament"),
 *                 @OA\Property(property="bobbin", type="string", example="152935226032002001I150/48/2/SZ/IM")
 *             )
 *         )
 *     ),
 *     @OA\Response(response=200, description="Data diterima, disimpan")
 * )
 */
public function storebaru(Request $request)
{
    return $this->logRequestResponse(function () use ($request) {

        // 1️⃣ Grade yang wajib ada prob
        $gradeNeedProb = ['SS', 'JL', 'CL', 'CB', 'WS'];

        // 2️⃣ Validation rules
        $rules = [
            'tracking_box_no' => 'required|string',
            'qty'             => 'required|integer|min:6',
            'grade'           => 'required|string|in:AL,AM,AE,A,WS,SS,CL,CB,JL',
            'bobbin'          => 'required|string|size:18',

        ];

        // Tambah rule prob sesuai grade
        if (in_array(strtoupper($request->grade), $gradeNeedProb)) {
            $rules['prob'] = 'required|string';
        } else {
            $rules['prob'] = 'nullable|string';
        }

        // 2a️⃣ Pesan custom
        $messages = [
            'bobbin.size' => '❌ Bobbin harus tepat 18 digit',
            'prob.required' => "❌ Reason (Prob) wajib diisi untuk grade {$request->grade}"
        ];

        // 3️⃣ Validasi
        $validated = $request->validate($rules, $messages);

        // 4️⃣ Normalisasi input
        $bobbin = strtoupper(trim($validated['bobbin']));
        $boxNo  = strtoupper(trim($validated['tracking_box_no']));
        $qty    = $validated['qty'];
        $grade  = strtoupper($validated['grade']);
        $prob   = $validated['prob'] ?? null;

        // 5️⃣ Parsing bobbin
        $merge    = substr($bobbin, 0, 5);
        $sys      = substr($bobbin, 5, 3);
        $position = substr($bobbin, 8, 2);
        $jdate    = substr($bobbin, 13, 3);
        $doff     = substr($bobbin, 16,2);

        // 6️⃣ Query box
        $boxQuery = DB::connection('oracle')
            ->table('XMF_TX_POY')
            ->where('BOXNO', $boxNo);

        // 7️⃣ Merge harus konsisten
        $existingMerge = $boxQuery->value('MERGE');
        if ($existingMerge && $existingMerge !== $merge) {
            return response()->json([
                'error'   => 'Validation error',
                'details' => [
                    'merge' => ['❌ Merge bobbin tidak sesuai dengan merge box ini.']
                ]
            ], 422);
        }

        // 8️⃣ Cek box penuh
        $countInBox = $boxQuery->count();
        if ($countInBox >= $qty) {
            return response()->json([
                'error'   => 'Validation error',
                'details' => [
                    'tracking_box_no' => ["📦 Box sudah penuh ({$countInBox}/{$qty})"]
                ]
            ], 422);
        }

        // 9️⃣ Duplicate bobbin di box yang sama
        $existsInBox = $boxQuery->where('BOBINNO', $bobbin)->exists();
        if ($existsInBox) {
            return response()->json([
                'error'   => 'Validation error',
                'details' => [
                    'bobbin' => ['❌ Bobbin ini sudah ada di database untuk box ini']
                ]
            ], 422);
        }

        // 🔟 Duplicate bobbin di box lain
        $existsInOtherBox = DB::connection('oracle')
            ->table('XMF_TX_POY')
            ->where('BOBINNO', $bobbin)
            ->where('BOXNO', '<>', $boxNo)
            ->exists();
        if ($existsInOtherBox) {
            return response()->json([
                'error'   => 'Validation error',
                'details' => [
                    'bobbin' => ['❌ Bobbin ini sudah terdaftar di Tracking Box lain']
                ]
            ], 422);
        }

        // 1️⃣1️⃣ Final reason
        $reason = in_array($grade, $gradeNeedProb) ? $prob : '0';

        // 1️⃣2️⃣ Insert data
        DB::connection('oracle')->table('XMF_TX_POY')->insert([
            'BOBINNO'       => $bobbin,
            'MERGE'         => $merge,
            'JDATE'         => $jdate,
            'SYS'           => $sys,
            'POSITION'      => $position,
            'DOFF'          => $doff,
            'GRADE'         => $grade,
            'BOXNO'         => $boxNo,
            'MOCKNO'        => $qty,
            'STATUSBOBIN'   => '1',
            'TRANSFERDATE'  => strtoupper(date('d-M-y')),
            'MODIFIEDAT'    => now(),
            'CREATEDAT'     => now(),
            'CARTON_NUMBER' => null,
            'REASON'        => $reason,
            'TROLLYNO'      => 1,
            'NILAI_PROB'    => 0,
        ]);

        // Hitung remaining slot
        $remaining = $qty - ($countInBox + 1);

        return response()->json([
            'message'   => 'Scan diterima',
            'merge'     => $merge,
            'remaining' => $remaining > 0
                ? "{$remaining} slot tersisa"
                : "Box sudah penuh"
        ], 200);

    }, $request);
}


/**
 * @OA\Post(
 *      path="/api/poy-transactions-fastbaru",
 *      tags={"PoyTransaction"},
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
 *                  @OA\Property(property="bobbin", type="string", example="1529303200200122601")
 *              )
 *          )
 *      ),
 *      @OA\Response(response=200, description="Data diterima, disimpan"),
 *      @OA\Response(response=422, description="Validasi atau aturan bisnis gagal")
 * )
 */
public function storefastbaru(Request $request)
{
    // Memastikan nilai mentah yang masuk dari client tercatat dengan benar di storage/logs/laravel.log
    \Log::info("RAW INPUT BOBBIN: " . $request->input('bobbin'));

    return $this->logRequestResponse(function () use ($request) {

        $gradeNeedProb = ['SS', 'JL', 'CL', 'CB', 'WS'];

        $rules = [
            'tracking_box_no' => 'required|string',
            'qty'             => 'required|integer|min:6',
            'grade'           => 'required|string|in:AL,AM,AE,A,WS,SS,CL,CB,JL',
            'bobbin'          => 'required|string|size:19',
        ];

        $rules['prob'] = in_array(strtoupper($request->grade), $gradeNeedProb)
            ? 'required|string'
            : 'nullable|string';

        $validated = $request->validate($rules);

        $bobbin = strtoupper(trim($validated['bobbin']));
        $grade  = strtoupper(trim($validated['grade']));
        $boxNo  = strtoupper(trim($validated['tracking_box_no']));
        $qty    = (int)$validated['qty'];
        $prob   = $validated['prob'] ?? null;

       $merge    = substr($bobbin, 0, 6);
       $sys      = substr($bobbin, 6, 3);
       $position = substr($bobbin, 9, 2);
       $jdate    = substr($bobbin, 14, 3);
       $doff     = substr($bobbin, 17, 2);

        $existing = DB::connection('oracle')
            ->table('XMF_TX_POY')
            ->where('BOBINNO', $bobbin)
            ->first();

        if ($existing) {
            $existingBox   = $existing->BOXNO ?? $existing->boxno ?? null;
            $existingMock  = $existing->MOCKNO ?? $existing->mockno ?? null;
            $existingGrade = strtoupper(trim($existing->GRADE ?? $existing->grade ?? ''));
            $statusBobin   = $existing->STATUSBOBIN ?? null;

            if ($statusBobin == '2') {
                $releaseBy = strtoupper(trim($existing->HOLD_BY ?? $existing->hold_by ?? 'UNKNOWN'));
                return response()->json([
                    'success' => false,
                    'message' => "❌ Bobbin sudah di-release oleh {$releaseBy} dengan grade {$existingGrade}"
                ], 422);
            }

            if (empty($existingBox) && empty($existingMock) && $existingGrade !== '' && $existingGrade !== $grade) {
                $holdByRaw = strtoupper(trim($existing->HOLD_BY ?? $existing->hold_by ?? ''));
                if (str_contains($holdByRaw, 'PCR')) {
                    $holdBy = 'PC';
                } elseif (str_contains($holdByRaw, 'QCR')) {
                    $holdBy = 'QC';
                } else {
                    $holdBy = null;
                }

                $message = $holdBy
                    ? "❌ Grade tidak sesuai dengan Hold sebelumnya. Grade ({$holdBy}) : {$existingGrade}"
                    : "❌ Grade tidak sesuai dengan Hold sebelumnya : {$existingGrade}";

                return response()->json([
                    'success' => false,
                    'message' => $message
                ], 422);
            }
        }

        $hold = DB::connection('oracle')
            ->table('XMF_ADVBAR_POY')
            ->select('HOLD_BY')
            ->where('HOLD_FLAG', 'Y')
            ->where('MERGE', $merge)
            ->where('SYS', $sys)
            ->where('POSITION', $position)
            ->where('JDATE', $jdate)
            ->where('DOFF', $doff)
            ->first();

        if ($hold) {
            $holdBy = strtoupper(trim($hold->HOLD_BY ?? $hold->hold_by ?? 'UNKNOWN'));
            return response()->json([
                'success' => false,
                'message' => "❌ Bobbin ini sedang di-HOLD oleh {$holdBy}, tidak bisa discan."
            ], 422);
        }

        if (!$existing || empty($existing->BOXNO)) {
            $count = DB::connection('oracle')
                ->table('XMF_TX_POY')
                ->where('BOXNO', $boxNo)
                ->where('STATUSBOBIN', '1')
                ->count();

            if ($count >= $qty) {
                return response()->json([
                    'success' => false,
                    'message' => "📦 Box sudah penuh ({$count}/{$qty})"
                ], 422);
            }
        }

        if (
            DB::connection('oracle')
                ->table('XMF_TX_POY')
                ->where('BOXNO', $boxNo)
                ->where('BOBINNO', $bobbin)
                ->exists()
        ) {
            return response()->json([
                'success' => false,
                'message' => "❌ Bobbin sudah ada di box ini"
            ], 422);
        }

        if (
            DB::connection('oracle')
                ->table('XMF_TX_POY')
                ->where('BOBINNO', $bobbin)
                ->where('BOXNO', '<>', $boxNo)
                ->exists()
        ) {
            return response()->json([
                'success' => false,
                'message' => "❌ Bobbin sudah ada di box lain"
            ], 422);
        }

        $existingMerge = DB::connection('oracle')
            ->table('XMF_TX_POY')
            ->where('BOXNO', $boxNo)
            ->value('MERGE');

        if ($existingMerge && $existingMerge !== $merge) {
            return response()->json([
                'success' => false,
                'message' => "❌ Merge tidak sesuai dengan box"
            ], 422);
        }

        if ($existing && empty($existing->BOXNO) && empty($existing->MOCKNO)) {
            DB::connection('oracle')
                ->table('XMF_TX_POY')
                ->where('BOBINNO', $bobbin)
                ->update([
                    'BOXNO'      => DB::raw("'" . $boxNo . "'"),
                    'MOCKNO'     => $qty,
                    'GRADE'      => $grade,
                    'REASON'     => in_array($grade, $gradeNeedProb) ? $prob : '0',
                    'MODIFIEDAT' => now(),
                ]);

            return response()->json([
                'success' => true,
                'message' => '✅ Updated ke box'
            ]);
        }

        DB::connection('oracle')
            ->table('XMF_TX_POY')
            ->insert([
                'TROLLYNO'     => 1,
                'BOBINNO'      => DB::raw("'" . $bobbin . "'"),
                'MERGE'        => DB::raw("'" . $merge . "'"),
                'SYS'          => DB::raw("'" . $sys . "'"),
                'POSITION'     => DB::raw("'" . $position . "'"),
                'JDATE'        => DB::raw("'" . $jdate . "'"),
                'DOFF'         => DB::raw("'" . $doff . "'"),
                'GRADE'        => $grade,
                'REASON'       => in_array($grade, $gradeNeedProb) ? $prob : '0',
                'BOXNO'        => DB::raw("'" . $boxNo . "'"),
                'MOCKNO'       => $qty,
                'STATUSBOBIN'  => '1',
                'TRANSFERDATE' => strtoupper(date('d-M-y')),
                'CREATEDAT'    => now(),
                'MODIFIEDAT'   => now(),
            ]);

        return response()->json([
            'success' => true,
            'message' => '✅ Insert sukses'
        ]);

    }, $request);
}

/**
 * @OA\Post(
 *      path="/api/poy-transactions-reprocess-fast-adv",
 *      tags={"PoyTransaction"},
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
 *      @OA\Response(response=200, description="Reprocess (update) / Insert sukses"),
 *      @OA\Response(response=422, description="Validation error")
 * )
 */
public function reprocessFastAdvanced(Request $request)
{
    return $this->logRequestResponse(function () use ($request) {

        $gradeNeedProb = ['SS', 'JL', 'CL', 'CB', 'WS'];

        // ================= VALIDATION =================
        $validated = $request->validate([
            'tracking_box_no' => 'required|string',
            'qty'             => 'required|integer|min:6',
            'grade'           => 'required|string|in:AL,AM,AE,A,WS,SS,CL,CB,JL',
            'bobbin'          => 'required|string|size:19',
            'prob'            => in_array(strtoupper($request->grade), $gradeNeedProb)
                                ? 'required|string'
                                : 'nullable|string',
        ], [
            'bobbin.size'   => '❌ Bobbin harus tepat 19 digit',
            'prob.required' => "❌ Reason wajib untuk grade {$request->grade}"
        ]);

        // ================= NORMALISASI (TRIM SEKALI DI AWAL) =================
        $bobbin = strtoupper(trim($validated['bobbin']));
        $grade  = strtoupper(trim($validated['grade']));
        $boxNo  = strtoupper(trim($validated['tracking_box_no']));
        $qty    = (int)$validated['qty'];
        $prob   = $validated['prob'] ?? null;

        // ================= PARSING =================
        $merge    = substr($bobbin, 0, 6);
        $sys      = substr($bobbin, 6, 3);
        $position = substr($bobbin, 9, 2);
        $jdate    = substr($bobbin, 14, 3);
        $doff     = substr($bobbin, 17, 2);

        $reason = in_array($grade, $gradeNeedProb) ? $prob : '0';

        // ================= 1️⃣ EXISTING CHECK (Optimized) =================
        $existing = DB::connection('oracle')
            ->table('XMF_TX_POY')
            ->where('BOBINNO', $bobbin)
            ->first();

        if ($existing) {
            $existingBox   = $existing->BOXNO ?? $existing->boxno ?? null;
            $existingMock  = $existing->MOCKNO ?? $existing->mockno ?? null;
            $existingGrade = strtoupper(trim($existing->GRADE ?? $existing->grade ?? ''));
            $statusBobin   = $existing->STATUSBOBIN ?? $existing->statusbobin ?? null;

            // 🔒 RELEASE CHECK
            if ($statusBobin == '2') {
                $releaseBy = strtoupper(trim($existing->HOLD_BY ?? $existing->hold_by ?? 'UNKNOWN'));

                return response()->json([
                    'success' => false,
                    'message' => "❌ Bobbin sudah di-release oleh {$releaseBy} dengan grade {$existingGrade}"
                ], 422);
            }

            // 🎯 GRADE MISMATCH
            if (empty($existingBox) && empty($existingMock)
                && $existingGrade !== '' && $existingGrade !== $grade) {

                $holdByRaw = strtoupper(trim($existing->HOLD_BY ?? $existing->hold_by ?? ''));

                if (str_contains($holdByRaw, 'PCR')) {
                    $holdBy = 'PC';
                } elseif (str_contains($holdByRaw, 'QCR')) {
                    $holdBy = 'QC';
                } else {
                    $holdBy = null;
                }

                $message = $holdBy
                    ? "❌ Grade tidak sesuai dengan Hold sebelumnya. Grade ({$holdBy}) : {$existingGrade}"
                    : "❌ Grade tidak sesuai dengan Hold sebelumnya : {$existingGrade}";

                return response()->json([
                    'success' => false,
                    'message' => $message
                ], 422);
            }
        }

        // ================= 2️⃣ HOLD CHECK (GLOBAL BLOCK) =================
        $hold = DB::connection('oracle')
            ->table('XMF_ADVBAR_POY')
            ->select('HOLD_BY')
            ->where('HOLD_FLAG', 'Y')
            ->where('MERGE', $merge)
            ->where('JDATE', $jdate)
            ->where('SYS', $sys)
            ->where('POSITION', $position)
            ->where('DOFF', $doff)
            ->first();

        if ($hold) {
            $holdBy = strtoupper(trim($hold->HOLD_BY ?? $hold->hold_by ?? 'UNKNOWN'));

            return response()->json([
                'success' => false,
                'message' => "❌ Tidak bisa reprocess, bobbin sedang di-HOLD oleh {$holdBy}"
            ], 422);
        }

        // ================= TRANSACTION (Optimized Queries) =================
        return DB::connection('oracle')->transaction(function () use (
            $bobbin, $boxNo, $qty, $grade, $merge,
            $sys, $position, $jdate, $doff, $reason
        ) {

            // 🔒 LOCK SEMUA ROW DI BOX TUJUAN (Tanpa TRIM agar index terbaca)
            $rowsInBox = DB::connection('oracle')
                ->table('XMF_TX_POY')
                ->where('BOXNO', $boxNo)
                ->lockForUpdate()
                ->get();

            $countInBox = $rowsInBox->count();

            // 🔍 CEK APAKAH BOBBIN SUDAH ADA DI DATABASE
            $existingBobbin = DB::connection('oracle')
                ->table('XMF_TX_POY')
                ->where('BOBINNO', $bobbin)
                ->lockForUpdate()
                ->first();

            $oldBox = $existingBobbin ? trim($existingBobbin->BOXNO ?? $existingBobbin->boxno ?? '') : null;
            $isMovingInsideSameBox = $existingBobbin && $oldBox === $boxNo;

            // 🔁 BOBBIN SAMA PERSIS DENGAN YANG SUDAH ADA DI BOX INI
            if ($isMovingInsideSameBox) {
                return response()->json([
                    'success' => false,
                    'message' => '❌ Bobbin sudah ada di box ini'
                ], 422);
            }

            // ================= 🎯 MERGE CHECK =================
            if ($rowsInBox->isNotEmpty()) {
                $existingMerge = trim($rowsInBox->first()->MERGE ?? $rowsInBox->first()->merge ?? '');
                if (!empty($existingMerge) && $existingMerge !== $merge) {
                    return response()->json([
                        'success' => false,
                        'message' => '❌ Merge tidak sesuai dengan box'
                    ], 422);
                }
            }

            // ================= 📦 BOX CAPACITY CHECK =================
            if (!$existingBobbin && $countInBox >= $qty) {
                return response()->json([
                    'success' => false,
                    'message' => "❌ Box {$boxNo} sudah penuh ({$countInBox}/{$qty})"
                ], 422);
            }

            // ================= UPDATE MODE (REPROCESS / PINDAH BOX) =================
            if ($existingBobbin) {
                DB::connection('oracle')
                    ->table('XMF_TX_POY')
                    ->where('BOBINNO', $bobbin)
                    ->update([
                        'BOXNO'         => $boxNo,
                        'MERGE'         => $merge,
                        'JDATE'         => $jdate,
                        'SYS'           => $sys,
                        'POSITION'      => $position,
                        'DOFF'          => $doff,
                        'GRADE'         => $grade,
                        'REASON'        => $reason,
                        'MOCKNO'        => $qty,
                        'STATUSBOBIN'   => 'R',
                        'CARTON_NUMBER' => null,
                        'TROLLYNO'      => 1,
                        'NILAI_PROB'    => 0,
                        'MODIFIEDAT'    => now(),
                    ]);

                return response()->json([
                    'success' => true,
                    'message' => "✅ Reprocess berhasil, bobbin ({$bobbin}) dipindahkan ke box ({$boxNo})"
                ], 200);
            }

            // ================= INSERT MODE =================
            DB::connection('oracle')
                ->table('XMF_TX_POY')
                ->insert([
                    'BOBINNO'       => $bobbin,
                    'MERGE'         => $merge,
                    'JDATE'         => $jdate,
                    'SYS'           => $sys,
                    'POSITION'      => $position,
                    'DOFF'          => $doff,
                    'GRADE'         => $grade,
                    'BOXNO'         => $boxNo,
                    'MOCKNO'        => $qty,
                    'STATUSBOBIN'   => '1',
                    'TRANSFERDATE'  => strtoupper(date('d-M-y')),
                    'CREATEDAT'     => now(),
                    'MODIFIEDAT'    => now(),
                    'CARTON_NUMBER' => null,
                    'REASON'        => $reason,
                    'TROLLYNO'      => 1,
                    'NILAI_PROB'    => 0,
                ]);

            return response()->json([
                'success' => true,
                'message' => '✅ Insert berhasil'
            ], 200);
        });

    }, $request);
}

/**
 * @OA\Post(
 *     path="/api/poy-transactions-reprocess-fast",
 *     tags={"PoyTransaction"},
 *     summary="Fast Reprocess Bobbin POY",
 *     @OA\RequestBody(
 *         required=true,
 *         @OA\MediaType(
 *             mediaType="application/x-www-form-urlencoded",
 *             @OA\Schema(
 *                 @OA\Property(property="tracking_box_no", type="string", example="3D25166027"),
 *                 @OA\Property(property="qty", type="integer", example=6),
 *                 @OA\Property(property="grade", type="string", example="A"),
 *                 @OA\Property(property="bobbin", type="string", example="152935226032002001I150/48/2/SZ/IM")
 *             )
 *         )
 *     ),
 *     @OA\Response(response=200, description="Reprocess sukses")
 * )
 */
public function reprocessFast(Request $request)
{
    return $this->logRequestResponse(function () use ($request) {

        $gradeNeedProb = ['SS', 'JL', 'CL', 'CB', 'WS'];

        // 1️⃣ Validasi input
        $validated = $request->validate([
            'tracking_box_no' => 'required|string',
            'qty'             => 'required|integer|min:6',
            'grade'           => 'required|string|in:AL,AM,AE,A,WS,SS,CL,CB,JL',
            'bobbin'          => 'required|string|size:18',
            'prob'            => in_array(strtoupper($request->grade), $gradeNeedProb)
                                ? 'required|string'
                                : 'nullable|string',
        ], [
            'bobbin.size'     => '❌ Bobbin harus tepat 18 digit',
            'prob.required' => "❌ Reason (Prob) wajib diisi untuk grade {$request->grade}"
        ]);

        $bobbin = strtoupper(trim($validated['bobbin']));
        $boxNo  = strtoupper(trim($validated['tracking_box_no']));
        $qty    = $validated['qty'];
        $grade  = strtoupper($validated['grade']);
        $prob   = $validated['prob'] ?? null;

        // Parsing bobbin
        $merge    = substr($bobbin, 0, 5);
        $sys      = substr($bobbin, 5, 3);
        $position = substr($bobbin, 8, 3);
        $jdate    = substr($bobbin, 11, 2);
        $doff     = substr($bobbin, 13,2);

        $reason = in_array($grade, $gradeNeedProb) ? $prob : '0';

        return DB::connection('oracle')->transaction(function () use (
            $bobbin, $boxNo, $qty, $grade, $merge,
            $sys, $position, $jdate, $doff, $reason
        ) {

            // 🔍 Lock bobbin jika ada
            $existingBobbin = DB::connection('oracle')
                ->table('XMF_TX_POY')
                ->where('BOBINNO', $bobbin)
                ->lockForUpdate()
                ->first();

            $oldBox = $existingBobbin->BOXNO ?? null;
            $isMovingInsideSameBox = $existingBobbin && $oldBox === $boxNo;

            // 🔒 Lock semua row di box tujuan
            $boxQuery = DB::connection('oracle')
                ->table('XMF_TX_POY')
                ->where('BOXNO', $boxNo)
                ->lockForUpdate();

            $rowsInBox = $boxQuery->get();
            $countInBox = $rowsInBox->count();

            // =====================================================
            // 5️⃣ Merge harus konsisten
            // =====================================================
            $existingMerge = $rowsInBox->first()->MERGE ?? null;
            if ($existingMerge && $existingMerge !== $merge) {
                return response()->json([
                    'error'   => 'Validation error',
                    'details' => [
                        'merge' => ['❌ Merge bobbin tidak sesuai dengan merge box ini.']
                    ]
                ], 422);
            }

            // =====================================================
            // 2️⃣ Cek box penuh
            // =====================================================
            if (!$isMovingInsideSameBox && $countInBox >= $qty) {
                return response()->json([
                    'error'   => 'Validation error',
                    'details' => [
                        'tracking_box_no' => ["📦 Box {$boxNo} sudah penuh ({$countInBox}/{$qty})"]
                    ]
                ], 422);
            }

            // =====================================================
            // 3️⃣ Cek duplicate bobbin di box yang sama
            // =====================================================
            if ($existingBobbin && $oldBox === $boxNo) {
                return response()->json([
                    'error'   => 'Validation error',
                    'details' => [
                        'bobbin' => ['❌ Bobbin ini sudah ada di database untuk box ini']
                    ]
                ], 422);
            }

            // =====================================================
            // 4️⃣ Cek bobbin di box lain
            // =====================================================
            $existsInOtherBox = DB::connection('oracle')
                ->table('XMF_TX_POY')
                ->where('BOBINNO', $bobbin)
                ->where('BOXNO', '<>', $boxNo)
                ->exists();
            if ($existsInOtherBox) {
                return response()->json([
                    'error'   => 'Validation error',
                    'details' => [
                        'bobbin' => ['❌ Bobbin ini sudah terdaftar di Tracking Box lain']
                    ]
                ], 422);
            }

            // =====================================================
            // 🔁 Reprocess atau insert baru
            // =====================================================
            if ($existingBobbin) {
                DB::connection('oracle')
                    ->table('XMF_TX_POY')
                    ->where('BOBINNO', $bobbin)
                    ->update([
                        'BOXNO'         => $boxNo,
                        'GRADE'         => $grade,
                        'REASON'        => $reason,
                        'MOCKNO'        => $qty,
                        'STATUSBOBIN'   => 'R',
                        'CARTON_NUMBER' => null,
                        'TROLLYNO'      => 1,
                        'MODIFIEDAT'    => now(),
                    ]);

                $remaining = $qty - ($isMovingInsideSameBox ? $countInBox : $countInBox + 1);

                return response()->json([
                    'message'   => 'Bobbin berhasil dipindahkan (reprocess)',
                    'merge'     => $merge,
                    'remaining' => $remaining > 0
                        ? "{$remaining} slot tersisa"
                        : "Box sudah penuh"
                ], 200);
            }

            // Insert baru
            DB::connection('oracle')
                ->table('XMF_TX_POY')
                ->insert([
                    'BOBINNO'       => $bobbin,
                    'MERGE'         => $merge,
                    'JDATE'         => $jdate,
                    'SYS'           => $sys,
                    'POSITION'      => $position,
                    'DOFF'          => $doff,
                    'GRADE'         => $grade,
                    'BOXNO'         => $boxNo,
                    'MOCKNO'        => $qty,
                    'STATUSBOBIN'   => '1',
                    'TRANSFERDATE'  => strtoupper(date('d-M-y')),
                    'MODIFIEDAT'    => now(),
                    'CREATEDAT'     => now(),
                    'CARTON_NUMBER' => null,
                    'REASON'        => $reason,
                    'TROLLYNO'      => 1,
                    'NILAI_PROB'    => 0,
                ]);

            $remaining = $qty - ($countInBox + 1);

            return response()->json([
                'message'   => 'Scan diterima (insert)',
                'merge'     => $merge,
                'remaining' => "{$remaining} slot tersisa"
            ], 200);

        });

    }, $request);
  }
}

<!DOCTYPE html>
<html>

<head>
    <style>
        @page {
            size: 150mm 100mm landscape;
            margin: 0;
        }

        body {
            margin: 0;
            padding: 0;
            width: 150mm;
            height: 100mm;
            font-family: Arial, sans-serif;
        }

        .label-container {
            width: 100%;
            box-sizing: border-box;
            padding: 3mm;
        }

        .barcode {
            text-align: center;
            margin: 2mm 0;
            padding: 1mm 0;
        }

        .inputs-bawah {
            display: flex;
            justify-content: space-between;
            margin-bottom: 0.5mm;
        }

        .inputs-bawah input {
            font-size: 9pt;
            padding: 1px 3px;
            border: none;
            outline: none;
            background: transparent;
        }

        .input-kiri {
            width: 50mm;
        }

        .input-kanan {
            width: 85mm;
            text-align: right;
            padding-right: 2mm;
        }

        .konten {
            font-size: 11pt;
            font-weight: bold;
        }

        .full-line {
            width: 95%;
            height: 0.6px;
            background-color: #000;
            margin: 0.5mm 0 1.2mm 0;
        }
    </style>
</head>

<body>
    @php
        use Carbon\Carbon;

        $mergeInput = $timbangan->merge ?? '';
        $mergeParts = explode(' ', $mergeInput, 2);
        $mergeNo = $mergeParts[0] ?? '';
        $denierFilament = $mergeParts[1] ?? '';
        $grade = $timbangan->grade ?? '';
        $noBobbins = $timbangan->no_bobbins ?? '-';

        $gross = floatval($timbangan->gross ?? 0);
        $net = floatval($timbangan->net ?? 0);
        $palletWeight = floatval($timbangan->pallet_weight ?? 0);
        $grossWeight = number_format($gross + $palletWeight, 2);
        $netWeight = number_format($net + $palletWeight, 2);

        $now = Carbon::now();
        $year = $now->format('y');
        $yearDay = $year . str_pad($now->dayOfYear, 3, '0', STR_PAD_LEFT);

        $nomorBerjalan = $timbangan->nomor_berjalan ?? '0000001';
        $kodeJenis = 'M';

        $prefixKodeProduksi = '44';
        if (stripos($denierFilament, 'FDY') !== false) {
            $prefixKodeProduksi = '33';
        } elseif (stripos($denierFilament, 'POY') !== false) {
            $prefixKodeProduksi = '44';
        }

        $kodeProduksi = $prefixKodeProduksi . $year . $kodeJenis . str_pad($nomorBerjalan, 7, '0', STR_PAD_LEFT);

        $barcodeData = implode(' ', [
            'D:' . $denierFilament,
            'G:' . $grade,
            'M:' . $mergeNo,
            'Y:' . $yearDay,
            'U:' . $noBobbins,
            'GW:' . $grossWeight,
            'NW:' . $netWeight,
            'C:' . $kodeJenis . str_pad($nomorBerjalan, 7, '0', STR_PAD_LEFT),
        ]);

        // Ambil Type/Packer
        $typeInitial = strtoupper(substr($timbangan->type ?? '-', 0, 1));
        $packedBy = $timbangan->packed_by ?? '-';
        $typePacker = "$typeInitial / $packedBy";
    @endphp

    <div class="label-container">
        <!-- Denier / Grade -->
        <div class="inputs-bawah">
            <input type="text" class="input-kiri" value="Denier / Filament" readonly>
            <input type="text" class="input-kanan" value="Grade" readonly>
        </div>
        <div class="inputs-bawah">
            <input type="text" class="input-kiri konten" value="{{ $denierFilament }}" readonly>
            <input type="text" class="input-kanan konten" value="{{ $grade }}" readonly>
        </div>

        <div class="full-line"></div>

        <!-- Merge No / Year Day -->
        <div class="inputs-bawah">
            <input type="text" class="input-kiri" value="Merge No" readonly>
            <input type="text" class="input-kanan" value="Year / Day" readonly>
        </div>
        <div class="inputs-bawah">
            <input type="text" class="input-kiri konten" value="{{ $mergeNo }}" readonly>
            <input type="text" class="input-kanan konten" value="{{ $yearDay }}" readonly>
        </div>

        <div class="full-line"></div>

        <!-- Units / Gross Weight -->
        <div class="inputs-bawah">
            <input type="text" class="input-kiri" value="Units" readonly>
            <input type="text" class="input-kanan" value="Gross Weight" readonly>
        </div>
        <div class="inputs-bawah">
            <input type="text" class="input-kiri konten" value="{{ $noBobbins }}" readonly>
            <input type="text" class="input-kanan konten" value="{{ $grossWeight }}" readonly>
        </div>

        <div class="full-line"></div>

        <!-- Type / Net -->
        <div class="inputs-bawah">
            <input type="text" class="input-kiri" value="Type/Packer : {{ $typePacker }}" readonly>
            <input type="text" class="input-kanan" value="Net Weight" readonly>
        </div>
        <div class="inputs-bawah">
            <input type="text" class="input-kiri" value="Carton No" readonly>
            <input type="text" class="input-kanan konten" value="{{ $netWeight }}" readonly>
        </div>
        <div class="inputs-bawah">
            <input type="text" class="input-kiri konten" value="{{ $kodeProduksi }}" readonly>
        </div>

        <div class="full-line"></div>

        <br>
        <!-- Barcode -->
        <div class="barcode">
            <img src="data:image/png;base64,{{ DNS1D::getBarcodePNG($kodeProduksi, 'C128', 2, 50) }}" alt="barcode" />
        </div>
    </div>
</body>

</html>

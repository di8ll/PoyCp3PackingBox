@extends('layouts.app')

@section('content')
    <div class="container-fluid">
        <div class="row justify-content-center">
            <div class="col-md-10">
                <div class="card shadow-lg">
                    <div class="card-header bg-primary text-white">
                        <div class="d-flex justify-content-between align-items-center">
                            <h4 class="mb-0">
                                <i class="fas fa-boxes mr-2"></i>Manual Packing
                            </h4>
                        </div>
                    </div>

                    <div class="card-body">
                        <form id="packingForm" method="POST" action="{{ route('timbangans.store') }}">
                            @csrf

                            <!-- Timbangan Section -->
                            <div class="form-section mb-4">
                                <h5 class="section-title bg-secondary text-white p-2 rounded">
                                    <i class="fas fa-balance-scale mr-2"></i>Timbangan
                                </h5>

                                <div class="row">
                                    <!-- Input Timbangan (ditambahkan sebelum Type) -->
                                    <div class="col-md-4">
                                        <div class="form-group">
                                            <label for="timbangan">Timbangan</label>
                                            <input type="text" class="form-control" id="timbangan" name="timbangan">
                                        </div>
                                    </div>

                                    <div class="col-md-4">
                                        <div class="form-group">
                                            <label for="type">Type</label>
                                            <select class="form-control select2" id="type" name="type">
                                                <option value="Normal" {{ old('type') == 'Normal' ? 'selected' : '' }}>
                                                    Normal</option>
                                                <option value="Special" {{ old('type') == 'Special' ? 'selected' : '' }}>
                                                    Special</option>
                                                <option value="Rework" {{ old('type') == 'Rework' ? 'selected' : '' }}>
                                                    Rework</option>
                                            </select>
                                        </div>
                                    </div>
                                    <div class="col-md-4">
                                        <div class="form-group">
                                            <label for="process_order">Process Order</label>
                                            <input type="text" class="form-control" id="process_order"
                                                name="process_order">
                                        </div>
                                    </div>
                                </div>
                                <div class="row">
                                    <div class="col-md-4">
                                        <div class="form-group">
                                            <label for="stand_weight">Stand Weight</label>
                                            <div class="input-group">
                                                <input type="number" class="form-control" id="stand_weight"
                                                    name="stand_weight">
                                                <div class="input-group-append">
                                                    <span class="input-group-text">kg</span>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-md-4">
                                        <div class="form-group">
                                            <label for="plant">Plant</label>
                                            <select class="form-control select2" id="plant" name="plant">
                                                <option value="Special">Special</option>
                                                <option value="Rework">Rework</option>
                                            </select>
                                        </div>
                                    </div>
                                    <div class="col-md-4">
                                        <div class="form-group">
                                            <label for="resource">Resource</label>
                                            <input type="text" class="form-control" id="resource" name="resource">
                                        </div>
                                    </div>
                                </div>
                                <div class="row">
                                    <div class="col-md-4">
                                        <div class="form-group">
                                            <label for="box_type">Box Type</label>
                                            <select class="form-control select2" id="box_type" name="box_type">
                                                <option value="Standard">Standard</option>
                                                <option value="Large">Large</option>
                                                <option value="Custom">Custom</option>
                                            </select>
                                        </div>
                                    </div>
                                    <div class="col-md-4">
                                        <div class="form-group">
                                            <label for="packing_date">Packing Date</label>
                                            <input type="datetime-local" class="form-control" id="packing_date"
                                                name="packing_date">
                                        </div>
                                    </div>
                                    <div class="col-md-4">
                                        <div class="form-group">
                                            <label for="tracking_box">Tracking Box</label>
                                            <input type="text" class="form-control" id="tracking_box"
                                                name="tracking_box">
                                        </div>
                                    </div>

                                </div>
                            </div>

                            <!-- Tracking Box Section -->
                            <div class="form-section mb-4">
                                <h5 class="section-title bg-info text-white p-2 rounded">
                                    <i class="fas fa-barcode mr-2"></i>Tracking Box
                                </h5>
                                <div class="row">
                                    <div class="col-md-3">
                                        <div class="form-group">
                                            <label for="grade">Grade</label>
                                            <input type="text" class="form-control" id="grade" name="grade">
                                        </div>
                                    </div>
                                    <div class="col-md-3">
                                        <div class="form-group">
                                            <label for="stand_wof_wt">Stand Doff Wt</label>
                                            <div class="input-group">
                                                <input type="number" class="form-control" id="stand_wof_wt"
                                                    name="stand_wof_wt">
                                                <div class="input-group-append">
                                                    <span class="input-group-text">kg</span>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-md-3">
                                        <div class="form-group">
                                            <label for="material_no">Material No</label>
                                            <input type="text" class="form-control" id="material_no"
                                                name="material_no">
                                        </div>
                                    </div>
                                    <div class="col-md-3">
                                        <div class="form-group">
                                            <label for="material_group">Material Group</label>
                                            <input type="text" class="form-control" id="material_group"
                                                name="material_group">
                                        </div>
                                    </div>
                                </div>
                                <div class="row">
                                    <div class="col-md-6">
                                        <div class="form-group">
                                            <label for="product_group">Product Group</label>
                                            <input type="text" class="form-control" id="product_group"
                                                name="product_group">
                                        </div>
                                    </div>
                                    <div class="col-md-6">
                                        <div class="form-group">
                                            <label for="carton_no">Carton No</label>
                                            <input type="text" class="form-control" id="carton_no" name="carton_no">
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- No Bobbins Section -->
                            <div class="form-section mb-4">
                                <h5 class="section-title bg-warning text-dark p-2 rounded">
                                    <i class="fas fa-layer-group mr-1 text-primary"></i>Bobbins
                                </h5>
                                <div class="row">
                                    <div class="col-md-3">
                                        <div class="form-group">
                                            <label for="no_bobbins">No Bobbins</label>
                                            <input type="text" class="form-control" id="no_bobbins" name="no_bobbins"
                                                placeholder="Masukkan No Bobbins">
                                        </div>
                                    </div>
                                    <div class="col-md-3">
                                        <div class="form-group">
                                            <label for="gross">Gross</label>
                                            <div class="input-group">
                                                <input type="number" class="form-control" id="gross"
                                                    name="gross">
                                                <div class="input-group-append">
                                                    <span class="input-group-text">kg</span>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    <!-- Tare Input -->
                                    <div class="col-md-3">
                                        <div class="form-group">
                                            <label for="tare">Tare</label>
                                            <div class="input-group">
                                                <input type="number" class="form-control" id="tare"
                                                    name="tare">
                                                <div class="input-group-append">
                                                    <span class="input-group-text">kg</span>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-md-3">
                                        <div class="form-group">
                                            <label for="description">Description</label>
                                            <input type="text" class="form-control" id="description"
                                                name="description">
                                        </div>
                                    </div>
                                </div>
                                <div class="row">
                                    <div class="col-md-3">
                                        <div class="form-group">
                                            <label for="uom">UOM</label>
                                            <select class="form-control" id="uom" name="uom">
                                                <option value="kg">kg</option>
                                                <option value="g">g</option>
                                                <option value="lb">lb</option>
                                            </select>
                                        </div>
                                    </div>
                                    <div class="col-md-3">
                                        <div class="form-group">
                                            <label for="gr_location">GR Location</label>
                                            <input type="text" class="form-control" id="gr_location"
                                                name="gr_location">
                                        </div>
                                    </div>
                                    <div class="col-md-3">
                                        <div class="form-group">
                                            <label for="pallet_no">Pallet No</label>
                                            <input type="text" class="form-control" id="pallet_no" name="pallet_no">
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Merge Section -->
                            <div class="form-section mb-4">
                                <h5 class="section-title bg-success text-white p-2 rounded">
                                    <i class="fas fa-object-group mr-2"></i>Merge
                                </h5>
                                <div class="row">
                                    <!-- Merge Input (baru ditambahkan) -->
                                    <div class="col-md-3">
                                        <div class="form-group">
                                            <label for="merge">Merge</label>
                                            <input type="text" class="form-control" id="merge" name="merge">
                                        </div>
                                    </div>
                                    <!-- Existing Inputs -->
                                    <div class="col-md-3">
                                        <div class="form-group">
                                            <label for="pallet_weight">Pallet Weight</label>
                                            <div class="input-group">
                                                <input type="number" class="form-control" id="pallet_weight"
                                                    name="pallet_weight">
                                                <div class="input-group-append">
                                                    <span class="input-group-text">kg</span>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-md-3">
                                        <div class="form-group">
                                            <label for="net">Net</label>
                                            <div class="input-group">
                                                <input type="number" class="form-control" id="net"
                                                    name="net">
                                                <div class="input-group-append">
                                                    <span class="input-group-text">kg</span>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-md-3">
                                        <div class="form-group">
                                            <label for="actual">Actual</label>
                                            <div class="input-group">
                                                <input type="number" class="form-control" id="actual"
                                                    name="actual">
                                                <div class="input-group-append">
                                                    <span class="input-group-text">kg</span>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div class="row">
                                    <div class="col-md-3">
                                        <div class="form-group">
                                            <label for="entity_name">Entity Name</label>
                                            <input type="text" class="form-control" id="entity_name"
                                                name="entity_name">
                                        </div>
                                    </div>
                                    <div class="col-md-6">
                                        <div class="form-group">
                                            <label for="quality_comment">Quality Comment</label>
                                            <textarea class="form-control" id="quality_comment" name="quality_comment" rows="2"></textarea>
                                        </div>
                                    </div>
                                    <div class="col-md-3">
                                        <div class="form-group">
                                            <label for="packed_by">Packed By</label>
                                            <input type="text" class="form-control" id="packed_by" name="packed_by">
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div class="form-group text-right">
                                <button type="reset" class="btn btn-outline-secondary mr-2">
                                    <i class="fas fa-undo mr-1"></i>Reset
                                </button>
                                <button type="submit" class="btn btn-primary">
                                    <i class="fas fa-save mr-1"></i>Print Packing Data
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection

@push('styles')
    <style>
        .form-section {
            border: 1px solid #dee2e6;
            border-radius: 5px;
            padding: 15px;
            background-color: #f8f9fa;
        }

        .section-title {
            margin-top: -30px;
            margin-bottom: 20px;
            width: fit-content;
            box-shadow: 0 2px 5px rgba(0, 0, 0, 0.1);
        }

        .card {
            border: none;
            border-radius: 10px;
            overflow: hidden;
        }

        .card-header {
            border-radius: 10px 10px 0 0 !important;
        }

        .select2-container--default .select2-selection--single {
            height: calc(2.25rem + 2px);
            padding: .375rem .75rem;
            border: 1px solid #ced4da;
        }
    </style>

    <script>
        $(document).ready(function() {
            $('.select2').select2({
                theme: 'bootstrap4',
                width: '100%'
            });

            // Set current datetime as default for packing date
            const now = new Date();
            const formattedDateTime = now.toISOString().slice(0, 16);
            $('#packing_date').val(formattedDateTime);

            // Tambahkan script untuk handle form submission dan auto-cetak
            $('#packingForm').on('submit', function(e) {
                e.preventDefault();

                // Tampilkan loading indicator (opsional)
                $('button[type="submit"]').prop('disabled', true).html(
                    '<i class="fas fa-spinner fa-spin"></i> Processing...');

                $.ajax({
                    url: $(this).attr('action'),
                    method: 'POST',
                    data: $(this).serialize(),
                    success: function(response) {
                        if (response.success) {
                            // Buka jendela cetak
                            const printWindow = window.open(response.print_url, '_blank');

                            // Fokus ke jendela cetak (opsional)
                            if (printWindow) {
                                printWindow.focus();
                            }

                            // Reset form setelah berhasil (opsional)
                            $('#packingForm')[0].reset();
                        }
                    },
                    error: function(xhr) {
                        alert('Terjadi kesalahan: ' + xhr.responseJSON.message);
                    },
                    complete: function() {
                        $('button[type="submit"]').prop('disabled', false).html(
                            '<i class="fas fa-save mr-1"></i>Save Packing Data');
                    }
                });
            });
        });
    </script>
@endpush

@push('scripts')
    <!-- Select2 -->
    <script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
    <script>
        $(document).ready(function() {
            $('.select2').select2({
                theme: 'bootstrap4',
                width: '100%'
            });

            // Set current datetime as default for packing date
            const now = new Date();
            const formattedDateTime = now.toISOString().slice(0, 16);
            $('#packing_date').val(formattedDateTime);
        });
    </script>
@endpush

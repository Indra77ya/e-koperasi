<?php

namespace App\Http\Controllers;

use App\Models\Loan;
use App\Models\Setting;
use App\Models\PenagihanLog;
use App\Models\PenagihanLapangan;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Yajra\DataTables\DataTables;
use Carbon\Carbon;

class CollectionController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
    }

    /**
     * Display the collection dashboard.
     */
    public function index(Request $request)
    {
        \App\Http\Controllers\LoanController::syncAllActiveIndefiniteLoans();
        // Counts (hanya pinjaman aktif / belum lunas)
        $countLancar = Loan::where('status', '!=', 'lunas')->where('kolektabilitas', 'Lancar')->count();
        $countDPK = Loan::where('status', '!=', 'lunas')->where('kolektabilitas', 'DPK')->count();
        $countKL = Loan::where('status', '!=', 'lunas')->where('kolektabilitas', 'Kurang Lancar')->count();
        $countDiragukan = Loan::where('status', '!=', 'lunas')->where('kolektabilitas', 'Diragukan')->count();
        $countMacet = Loan::where('status', '!=', 'lunas')->where('kolektabilitas', 'Macet')->count();
        $countLunas = Loan::where('status', 'lunas')->count();

        // Reminders: We'll use DataTables for this now.
        return view('collections.index', compact('countLancar', 'countDPK', 'countKL', 'countDiragukan', 'countMacet', 'countLunas'));
    }

    /**
     * DataTables for Reminder List
     */
    public function remindersData(Request $request)
    {
        $query = Loan::where('status', '!=', 'lunas')
            ->whereHas('installments', function ($q) {
                $q->where('status', 'belum_lunas')
                  ->whereBetween('tanggal_jatuh_tempo', [today(), today()->addDays(3)]);
            })
            ->with(['member', 'nasabah', 'installments']);

        return DataTables::of($query)
            ->filter(function ($query) use ($request) {
                if ($request->has('search') && $request->get('search')['value']) {
                    $search = $request->get('search')['value'];
                    $query->where(function($q) use ($search) {
                        $q->where('kode_pinjaman', 'like', "%{$search}%")
                          ->orWhereHas('member', function($mq) use ($search) {
                              $mq->where('nama', 'like', "%{$search}%");
                          })
                          ->orWhereHas('nasabah', function($nq) use ($search) {
                              $nq->where('nama', 'like', "%{$search}%");
                          });
                    });
                }
            })
            ->addColumn('borrower', function ($loan) {
                return $loan->member ? $loan->member->nama : ($loan->nasabah ? $loan->nasabah->nama : '-');
            })
            ->addColumn('due_dates', function ($loan) {
                $html = '';
                $dueInstallments = $loan->installments
                    ->where('status', 'belum_lunas')
                    ->where('tanggal_jatuh_tempo', '<=', today()->addDays(3));

                foreach ($dueInstallments as $ins) {
                    $html .= '<span class="badge badge-warning mr-1">' . $ins->tanggal_jatuh_tempo->format('d/m/Y') . '</span>';
                }
                return $html;
            })
            ->addColumn('remaining_bill', function ($loan) {
                $total = $loan->installments->where('status', 'belum_lunas')->sum('total_angsuran');
                return 'Rp ' . number_format($total, 0, ',', '.');
            })
            ->addColumn('action', function ($loan) {
                return '<a href="'.route('loans.show', $loan->id).'" class="btn btn-sm btn-primary">Detail</a>';
            })
            ->rawColumns(['due_dates', 'action'])
            ->make(true);
    }

    /**
     * DataTables for Loan List by Status
     */
    public function data(Request $request)
    {
        $status = $request->input('kolektabilitas');
        $lunasOnly = $request->input('lunas_only');

        $query = Loan::with(['member', 'nasabah', 'installments']);

        if ($lunasOnly) {
            $query->where('status', 'lunas');
        } else {
            $query->where('status', '!=', 'lunas');
        }

        if ($status) {
            $query->where('kolektabilitas', $status);
        }

        return DataTables::of($query)
            ->addColumn('borrower', function ($loan) {
                return $loan->member ? $loan->member->nama : ($loan->nasabah ? $loan->nasabah->nama : '-');
            })
            ->addColumn('address', function ($loan) {
                $address = $loan->member ? $loan->member->alamat : ($loan->nasabah ? $loan->nasabah->alamat : '-');
                return $address;
            })
            ->addColumn('area', function ($loan) {
                return $loan->area;
            })
            ->editColumn('status', function ($loan) {
                if ($loan->status == 'diajukan') {
                    return '<span class="badge badge-warning">Diajukan</span>';
                } elseif ($loan->status == 'disetujui') {
                    return '<span class="badge badge-info">Disetujui</span>';
                } elseif ($loan->status == 'berjalan') {
                    return '<span class="badge badge-primary">Berjalan</span>';
                } elseif ($loan->status == 'lunas') {
                    return '<span class="badge badge-success">Lunas</span>';
                } elseif ($loan->status == 'macet') {
                    return '<span class="badge badge-danger">Macet</span>';
                } elseif ($loan->status == 'ditolak') {
                    return '<span class="badge badge-secondary">Ditolak</span>';
                }
                return '<span class="badge badge-secondary">' . $loan->status . '</span>';
            })
            ->addColumn('overdue_days', function ($loan) {
                return $loan->days_past_due . ' Hari';
            })
            ->addColumn('action', function ($loan) {
                return '<a href="'.route('loans.show', $loan->id).'" class="btn btn-sm btn-primary">Detail</a>';
            })
            ->rawColumns(['status', 'action'])
            ->make(true);
    }

    /**
     * Store a collection log.
     */
    public function storeLog(Request $request)
    {
        $request->validate([
            'pinjaman_id' => 'required|exists:pinjaman,id',
            'metode_penagihan' => 'required',
            'hasil_penagihan' => 'required',
            'catatan' => 'nullable|string',
            'tanggal_janji_bayar' => 'nullable|date',
        ]);

        PenagihanLog::create([
            'pinjaman_id' => $request->pinjaman_id,
            'user_id' => Auth::id(),
            'metode_penagihan' => $request->metode_penagihan,
            'hasil_penagihan' => $request->hasil_penagihan,
            'catatan' => $request->catatan,
            'tanggal_janji_bayar' => $request->tanggal_janji_bayar,
        ]);

        return back()->with('success', 'Riwayat penagihan berhasil ditambahkan.');
    }

    /**
     * Add to Field Collection Queue.
     */
    public function addToFieldQueue(Request $request)
    {
        $request->validate([
            'pinjaman_id' => 'required|exists:pinjaman,id',
            'petugas_id' => 'nullable|exists:users,id',
            'tanggal_rencana_kunjungan' => 'required|date',
            'catatan_tugas' => 'nullable|string',
        ]);

        PenagihanLapangan::create([
            'pinjaman_id' => $request->pinjaman_id,
            'petugas_id' => $request->petugas_id,
            'tanggal_rencana_kunjungan' => $request->tanggal_rencana_kunjungan,
            'status' => 'baru',
            'catatan_tugas' => $request->catatan_tugas,
        ]);

        return back()->with('success', 'Berhasil ditambahkan ke antrian lapangan.');
    }

    /**
     * View Field Queue
     */
    public function fieldQueue()
    {
        $queue = PenagihanLapangan::with(['loan.member', 'loan.nasabah', 'petugas'])
            ->where('status', '!=', 'selesai')
            ->orderBy('tanggal_rencana_kunjungan', 'asc')
            ->get();

        return view('collections.field_queue', compact('queue'));
    }

    /**
     * Update Field Queue Status
     */
    public function updateFieldQueueStatus(Request $request, $id)
    {
        $request->validate([
            'status' => 'required|in:selesai,batal,dalam_proses',
        ]);

        $task = PenagihanLapangan::findOrFail($id);
        $task->status = $request->status;
        $task->save();

        // Sync with Collection History (Timeline)
        if ($request->status == 'selesai' || $request->status == 'batal') {
            PenagihanLog::create([
                'pinjaman_id' => $task->pinjaman_id,
                'user_id' => Auth::id(),
                'metode_penagihan' => 'Kunjungan Lapangan',
                'hasil_penagihan' => $request->status == 'selesai' ? 'Tugas Selesai' : 'Tugas Dibatalkan',
                'catatan' => "Status antrian lapangan diperbarui menjadi " . $request->status . ". \nCatatan Tugas: " . $task->catatan_tugas,
                'tanggal_janji_bayar' => null,
            ]);
        }

        return back()->with('success', 'Status tugas berhasil diperbarui.');
    }

    /**
     * Refresh Collectibility Statuses
     * Loops through active loans and updates their status based on overdue days.
     */
    /**
     * Print for DC
     */
    public function printDC(Request $request)
    {
        $status = $request->input('kolektabilitas');

        $query = Loan::with(['member', 'nasabah', 'installments'])
            ->where('status', '!=', 'lunas');

        if ($status) {
            $query->where('kolektabilitas', $status);
        }

        $loans = $query->get();

        $groupedLoans = $loans->groupBy('area');

        // Sort by area name
        $groupedLoans = $groupedLoans->sortKeys();

        return view('collections.print_dc', compact('groupedLoans', 'status'));
    }

    public function refreshCollectibility()
    {
        $loans = Loan::all();
        $countUpdated = 0;

        // Fetch thresholds from settings
        $dpkDays = Setting::get('col_dpk_days', 1);
        $klDays = Setting::get('col_kl_days', 91);
        $diragukanDays = Setting::get('col_diragukan_days', 121);
        $macetDays = Setting::get('col_macet_days', 181);

        foreach ($loans as $loan) {
            $dpd = $loan->days_past_due;
            $newStatus = 'Lancar';

            if ($dpd < $dpkDays) {
                $newStatus = 'Lancar';
            } elseif ($dpd < $klDays) {
                $newStatus = 'DPK';
            } elseif ($dpd < $diragukanDays) {
                $newStatus = 'Kurang Lancar';
            } elseif ($dpd < $macetDays) {
                $newStatus = 'Diragukan';
            } else {
                $newStatus = 'Macet';
            }

            if ($loan->kolektabilitas !== $newStatus) {
                $loan->kolektabilitas = $newStatus;
                $loan->save();
                $countUpdated++;
            }
        }

        return back()->with('success', "Status kolektabilitas diperbarui. $countUpdated data berubah.");
    }
}

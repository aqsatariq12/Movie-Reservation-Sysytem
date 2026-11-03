<?php

use App\Http\Controllers\HomeController;
use App\Http\Controllers\MovieController;
use App\Http\Controllers\BookingController;
use App\Http\Controllers\Customer\SeatMapController;
use App\Http\Controllers\Customer\HoldController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Admin\ScreenController;
use App\Http\Controllers\Admin\ShowtimeController;
use App\Http\Controllers\Admin\MovieController as AdminMovieController;
use App\Http\Controllers\Admin\GenreController;
use App\Http\Controllers\Admin\CustomerController;
use App\Http\Controllers\Admin\StaffController;
use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Admin\FailedJobController;
use App\Http\Controllers\Admin\AuditLogController;
use App\Http\Controllers\Admin\ReportController;
use App\Http\Controllers\StripePaymentController;
use App\Http\Controllers\StripeWebhookController;
use App\Http\Controllers\TicketController;
use App\Models\Booking;
use Illuminate\Http\Request;
use App\Http\Controllers\Admin\BookingController as AdminBookingController;
use App\Http\Controllers\Admin\PaymentController as AdminPaymentController;
use App\Http\Controllers\Admin\RefundController;
use App\Http\Controllers\Admin\TicketScannerController;
use App\Http\Controllers\Staff\TodayShowtimesController;
use App\Http\Controllers\Staff\BookingLookupController;
use App\Http\Controllers\Staff\AdmittedResultController;
use App\Http\Controllers\Staff\ShowRosterController;
use Illuminate\Support\Facades\Schema;

Route::get('/', HomeController::class)->name('home');

Route::get('/dashboard', function () {
    return redirect()->route('home');
})->middleware(['auth', 'verified'])->name('dashboard');

Route::get('/movies', [MovieController::class, 'index'])->name('movies.index');

Route::get('/movies/{movie}', [MovieController::class, 'show'])
    ->name('movies.show');

Route::middleware(['auth', 'verified', 'customer'])->group(function () {
    Route::get('/my-bookings', [BookingController::class, 'index'])->name('bookings.index');
    Route::get('/my-bookings/{booking}', [BookingController::class, 'show'])->name('bookings.show');
    Route::get('/my-bookings/{booking}/cancel', [BookingController::class, 'confirmCancel'])->name('bookings.cancel.confirm');
    Route::post('/my-bookings/{booking}/cancel', [BookingController::class, 'cancel'])
        ->name('bookings.cancel');
    Route::get('/my-bookings/{booking}/cancelled', [BookingController::class, 'cancelled'])->name('bookings.cancelled');
    // Logic phase: Route::post('/my-bookings/{booking}/cancel', ...)->name('bookings.cancel');

    // Seat selection and seat holds
    Route::get('/showtimes/{showtime}/seats', [SeatMapController::class, 'show'])
        ->name('showtimes.seats');

    Route::post('/showtimes/{showtime}/holds', [HoldController::class, 'store'])
        ->name('holds.store');

    Route::get('/holds/{hold}', [HoldController::class, 'show'])
        ->name('holds.show');

    Route::delete('/holds/{hold}', [HoldController::class, 'destroy'])
        ->name('holds.destroy');

});

/*
|--------------------------------------------------------------------------
| Staff Routes
|--------------------------------------------------------------------------
*/

// Staff-only ticket scanner
Route::middleware(['auth', 'verified', 'staff'])
    ->prefix('staff')
    ->name('ui.staff.')
    ->group(function () {
        Route::get('/ticket-scanner', [TicketScannerController::class, 'index'])
            ->name('scanner');

        Route::post('/ticket-scanner/scan', [TicketScannerController::class, 'scan'])
            ->name('scanner.scan');

        Route::get('/admitted', [AdmittedResultController::class, 'index'])
            ->name('admitted');

        Route::get('/scan', function () {
            return redirect()->route('ui.staff.scanner');
        })->name('scan');
    });

// Staff and admin operational pages
Route::middleware(['auth', 'verified', 'staff_or_admin'])
    ->prefix('staff')
    ->name('ui.staff.')
    ->group(function () {
        Route::get('/today', [TodayShowtimesController::class, 'index'])
            ->name('today');

        Route::get('/lookup', [BookingLookupController::class, 'index'])
            ->name('lookup');

        Route::get('/roster', [ShowRosterController::class, 'index'])
            ->name('roster');

        Route::view('/rejections', 'staff.six-rejection-results')
            ->name('rejections');

        Route::view('/supporting-customer', 'staff.supporting-customer')
            ->name('supporting-customer');
    });

Route::middleware(['auth', 'verified', 'admin'])
    ->prefix('admin')
    ->name('admin.')
    ->group(function () {

        Route::get('/dashboard', function () {
            $today = now()->startOfDay();
            $next24Hours = now()->addHours(24);

            // Basic cinema statistics
            $moviesCount = \App\Models\Movie::count();
            $screensCount = \App\Models\Screen::count();
            $showtimesCount = \App\Models\Showtime::count();
            $bookingsCount = \App\Models\Booking::count();

            // Confirmed bookings today
            $confirmedToday = \App\Models\Booking::where(
                'status',
                \App\Enums\BookingStatus::Confirmed->value
            )->whereBetween('confirmed_at', [$today, now()])
                ->count();

            // Revenue received today
            $revenueToday = \App\Models\Payment::where(
                'status',
                \App\Enums\PaymentStatus::Paid->value
            )->whereBetween('paid_at', [$today, now()])
                ->sum('amount_cents');

            // Successful refunds completed today
            $refundsToday = \App\Models\Refund::where(
                'status',
                \App\Enums\RefundStatus::Succeeded->value
            )->whereBetween('completed_at', [$today, now()])
                ->sum('amount_cents');

            $netCashMovementToday = $revenueToday - $refundsToday;
            // Upcoming showtimes within the next 24 hours
            $upcomingShowtimes = \App\Models\Showtime::with(['movie', 'screen'])
                ->withCount([
                    'showtimeSeats as total_seats',
                    'showtimeSeats as sold_seats' => function ($query) {
                    $query->where(
                        'status',
                        \App\Enums\ShowtimeSeatStatus::Sold->value
                    );
                },
                ])
                ->where('status', \App\Enums\ShowtimeStatus::Scheduled->value)
                ->whereBetween('starts_at', [now(), $next24Hours])
                ->orderBy('starts_at')
                ->get();
            $upcomingShowtimesCount = $upcomingShowtimes->count();
            // Overall occupancy for upcoming showtimes
            $totalSeats = $upcomingShowtimes->sum('total_seats');
            $soldSeats = $upcomingShowtimes->sum('sold_seats');

            $occupancy = $totalSeats > 0
                ? round(($soldSeats / $totalSeats) * 100)
                : 0;

            // Hourly confirmed bookings today
            $hourlyBookings = \App\Models\Booking::where(
                'status',
                \App\Enums\BookingStatus::Confirmed->value
            )->whereBetween('confirmed_at', [$today, now()])
                ->get(['confirmed_at'])
                ->groupBy(fn($booking) => $booking->confirmed_at->format('H'));

            $salesChart = collect(range(0, now()->hour))
                ->map(function ($hour) use ($hourlyBookings) {
                    return [
                        'hour' => str_pad($hour, 2, '0', STR_PAD_LEFT) . ':00',
                        'sales' => $hourlyBookings->get(
                            str_pad($hour, 2, '0', STR_PAD_LEFT),
                            collect()
                        )->count(),
                    ];
                });

            // Needs attention
            $failedRefunds = \App\Models\Refund::where(
                'status',
                \App\Enums\RefundStatus::Failed->value
            )->count();

            $stuckPayments = \App\Models\Payment::where(
                'status',
                \App\Enums\PaymentStatus::Pending->value
            )->where('created_at', '<', now()->subMinutes(
                        \App\Models\Payment::STUCK_AFTER_MINUTES
                    ))->count();

            $failedWebhooks = \App\Models\WebhookEvent::where(
                'status',
                \App\Enums\WebhookEventStatus::Failed->value
            )->count();

            $failedJobs = Schema::hasTable('failed_jobs')
                ? \Illuminate\Support\Facades\DB::table('failed_jobs')->count()
                : 0;

            return view('admin.dashboard', compact(
                'moviesCount',
                'screensCount',
                'showtimesCount',
                'bookingsCount',
                'confirmedToday',
                'netCashMovementToday',
                'revenueToday',
                'refundsToday',
                'upcomingShowtimesCount',
                'occupancy',
                'soldSeats',
                'totalSeats',
                'salesChart',
                'failedRefunds',
                'stuckPayments',
                'failedWebhooks',
                'failedJobs',
                'upcomingShowtimes'
            ));
        })->name('dashboard');


        // Screen management
        Route::resource('screens', ScreenController::class)
            ->except(['edit']);

        // Movie management
        Route::resource('movies', AdminMovieController::class)
            ->except(['show', 'destroy']);

        // Customer directory (records are retained: no create/edit/delete)
        Route::resource('customers', CustomerController::class)
            ->only(['index', 'show']);

        Route::patch('/movies/{movie}/archive', [AdminMovieController::class, 'archive'])
            ->name('movies.archive');
        // Genre management (create/edit/delete states live on the index page)
        Route::resource('genres', GenreController::class)
            ->only(['index', 'store', 'update', 'destroy']);

        Route::post('/screens/{screen}/sync-seats', [ScreenController::class, 'syncSeats'])
            ->name('screens.sync-seats');

        // Showtime management
        Route::resource('showtimes', ShowtimeController::class)
            ->except(['show', 'destroy']);

        Route::get('/showtimes/{showtime}/cancel', [ShowtimeController::class, 'confirmCancel'])
            ->name('showtimes.cancel');
        Route::post('/showtimes/{showtime}/cancel', [ShowtimeController::class, 'cancel'])
            ->name('showtimes.cancel.store');


        // Booking management (read-only list, detail + CSV export)
        // Booking management (read-only list, detail + CSV export)
// Booking management
        Route::get('/bookings', [AdminBookingController::class, 'index'])
            ->name('bookings.index');

        Route::get('/bookings/export', [AdminBookingController::class, 'export'])
            ->name('bookings.export');

        Route::get('/bookings/{booking}/cancel', [AdminBookingController::class, 'confirmCancel'])
            ->whereNumber('booking')
            ->name('bookings.cancel');

        Route::post('/bookings/{booking}/cancel', [AdminBookingController::class, 'cancel'])
            ->whereNumber('booking')
            ->name('bookings.cancel.store');

        Route::get('/bookings/{booking}', [AdminBookingController::class, 'show'])
            ->whereNumber('booking')
            ->name('bookings.show');

        // Payments (read-only list + CSV export)
        Route::get('/payments', [AdminPaymentController::class, 'index'])
            ->name('payments.index');

        Route::get('/payments/export', [AdminPaymentController::class, 'export'])
            ->name('payments.export');

        Route::get('/payments/{payment}', [AdminPaymentController::class, 'show'])
            ->whereNumber('payment')
            ->name('payments.show');

        // Refund management (read-only list)
        // Refund management
        Route::get('/refunds', [RefundController::class, 'index'])
            ->name('refunds.index');

        Route::post('/refunds/{refund}/retry', [RefundController::class, 'retry'])
            ->whereNumber('refund')
            ->name('refunds.retry');

        // Staff & admin role management
        Route::get('/staff', [StaffController::class, 'index'])->name('staff.index');
        Route::patch('/staff/{user}/role', [StaffController::class, 'updateRole'])->name('staff.role.update');

        // Reservation settings
        Route::get('/settings', [SettingsController::class, 'edit'])->name('settings.edit');
        Route::put('/settings', [SettingsController::class, 'update'])->name('settings.update');

        // Failed background jobs
        Route::get('/failed-jobs', [FailedJobController::class, 'index'])->name('failed-jobs.index');
        Route::get('/failed-jobs/{uuid}', [FailedJobController::class, 'show'])->whereUuid('uuid')->name('failed-jobs.show');
        Route::post('/failed-jobs/{uuid}/retry', [FailedJobController::class, 'retry'])->whereUuid('uuid')->name('failed-jobs.retry');
        Route::delete('/failed-jobs/{uuid}', [FailedJobController::class, 'destroy'])->whereUuid('uuid')->name('failed-jobs.destroy');


        // Audit log
        // Audit log (read-only)
        Route::get('/audit-log', [AuditLogController::class, 'index'])->name('audit.index');

        // Sales reports
        Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
        Route::get('/reports/export', [ReportController::class, 'export'])->name('reports.export');
    });


/*
|--------------------------------------------------------------------------
| Stripe Payments and Customer Tickets
|--------------------------------------------------------------------------
*/

Route::middleware('auth')->group(function () {
    Route::post('/bookings/{booking}/checkout', [StripePaymentController::class, 'checkout'])
        ->name('payment.checkout');

    Route::get('/payment/success', [StripePaymentController::class, 'success'])
        ->name('payment.success');

    Route::get('/payment/cancel', [StripePaymentController::class, 'cancel'])
        ->name('payment.cancel');

    Route::get('/payment/failed', [StripePaymentController::class, 'failed'])
        ->name('payment.failed');

    Route::get('/payment/expired', [StripePaymentController::class, 'expired'])
        ->name('payment.expired');

    Route::get('/payment/late-refund', [StripePaymentController::class, 'lateRefund'])
        ->name('payment.late-refund');

    Route::get('/bookings/{booking}/recovery-states', function (Request $request, Booking $booking) {
        abort_unless(
            (int) $booking->user_id === (int) $request->user()->id,
            403
        );

        return view('bookings.recovery-states', [
            'booking' => $booking->load(['payments', 'hold']),
        ]);
    })->name('booking.recovery-states');

    Route::post('/bookings/{booking}/release-hold', [StripePaymentController::class, 'releaseHold'])
        ->name('booking.release-hold');

    Route::get('/bookings/{booking}/tickets', [TicketController::class, 'show'])
        ->name('booking.tickets');
});

Route::post('/stripe/webhook', [StripeWebhookController::class, 'handle'])
    ->name('stripe.webhook');


// TEMP: preview error pages. Remove when done.
require __DIR__ . '/settings.php';
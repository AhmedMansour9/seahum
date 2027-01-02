<?php

use App\Http\Controllers\RestAPI\v2\delivery_man\AdsBalanceController;
use App\Http\Controllers\RestAPI\v2\delivery_man\AppPromotionController;
use App\Http\Controllers\RestAPI\v2\delivery_man\auth\LoginController as DeliveryManLoginController;
use App\Http\Controllers\RestAPI\v2\delivery_man\ChatController as DeliveryChatController;
use App\Http\Controllers\RestAPI\v2\delivery_man\DeliveryManController;
use App\Http\Controllers\RestAPI\v2\delivery_man\DeliveryManOrderActionController;
use App\Http\Controllers\RestAPI\v2\delivery_man\CashBoxController;
use App\Http\Controllers\RestAPI\v2\delivery_man\QuickExpenseController;
use App\Http\Controllers\RestAPI\v2\delivery_man\SupplierController;
use App\Http\Controllers\RestAPI\v2\delivery_man\FinanceController;
use App\Http\Controllers\RestAPI\v2\delivery_man\DeliveryManRouteController;
use App\Http\Controllers\RestAPI\v2\delivery_man\OrderNotesFeedController;
use App\Http\Controllers\RestAPI\v2\delivery_man\ReceiptPrintController;
use App\Http\Controllers\RestAPI\v2\delivery_man\StaffOrderController;
use App\Http\Controllers\RestAPI\v2\delivery_man\StaffPlaceController;
use App\Http\Controllers\RestAPI\v2\delivery_man\StaffWarehouseController;
use App\Http\Controllers\RestAPI\v2\delivery_man\WeeklyBonusController;
use App\Http\Controllers\RestAPI\v2\delivery_man\WithdrawController;
use App\Http\Controllers\RestAPI\v2\PrintStationController;
use App\Http\Controllers\RestAPI\v2\seller\auth\ForgotPasswordController;
use App\Http\Controllers\RestAPI\v2\seller\auth\LoginController;
use App\Http\Controllers\RestAPI\v2\seller\auth\RegisterController;
use App\Http\Controllers\RestAPI\v2\seller\BrandController;
use App\Http\Controllers\RestAPI\v2\seller\ChatController as VendorChatController;
use App\Http\Controllers\RestAPI\v2\seller\OrderController;
use App\Http\Controllers\RestAPI\v2\seller\ProductController;
use App\Http\Controllers\RestAPI\v2\seller\RefundController;
use App\Http\Controllers\RestAPI\v2\seller\SellerController;
use App\Http\Controllers\RestAPI\v2\seller\shippingController;
use App\Http\Controllers\RestAPI\v2\seller\ShippingMethodController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Old Seller Mobile APP API Routes
|--------------------------------------------------------------------------
*/

Route::group(['namespace' => 'RestAPI\v2', 'prefix' => 'v2', 'middleware' => ['api_lang']], function () {
    Route::group(['prefix' => 'seller', 'namespace' => 'seller'], function () {

        Route::controller(SellerController::class)->group(function () {
            Route::get('seller-info', 'seller_info');
            Route::get('account-delete', 'account_delete');
            Route::get('seller-delivery-man', 'seller_delivery_man');
            Route::get('shop-product-reviews', 'shop_product_reviews');
            Route::get('shop-product-reviews-status', 'shop_product_reviews_status');
            Route::put('seller-update', 'seller_info_update');
            Route::get('monthly-earning', 'monthly_earning');
            Route::get('monthly-commission-given', 'monthly_commission_given');
            Route::put('cm-firebase-token', 'update_cm_firebase_token');

            Route::get('shop-info', 'shop_info');
            Route::get('transactions', 'transaction');
            Route::put('shop-update', 'shop_info_update');

            Route::post('balance-withdraw', 'withdraw_request');
            Route::delete('close-withdraw-request', 'close_withdraw_request');
        });

        Route::group(['prefix' => 'brands'], function () {
            Route::controller(BrandController::class)->group(function () {
                Route::get('/', 'getBrands');
            });
        });

        Route::group(['prefix' => 'products'], function () {
            Route::controller(ProductController::class)->group(function () {
                Route::post('upload-images', 'upload_images');
                Route::post('upload-digital-product', 'upload_digital_product');
                Route::post('add', 'add_new');
                Route::get('list', 'list');
                Route::get('stock-out-list', 'stock_out_list');
                Route::get('status-update', 'status_update');
                Route::get('edit/{id}', 'edit');
                Route::put('update/{id}', 'update');
                Route::delete('delete/{id}', 'delete');
                Route::get('barcode/generate', 'barcode_generate');
            });
        });

        Route::group(['prefix' => 'orders'], function () {
            Route::controller(OrderController::class)->group(function () {
                Route::get('list', 'list');
                Route::get('/{id}', 'details');
                Route::put('order-detail-status/{id}', 'order_detail_status');
                Route::put('assign-delivery-man', 'assign_delivery_man');
                Route::put('order-wise-product-upload', 'digital_file_upload_after_sell');
                Route::put('delivery-charge-date-update', 'amount_date_update');
                Route::post('assign-third-party-delivery', 'assign_third_party_delivery');
                Route::post('update-payment-status', 'update_payment_status');
            });
        });

        Route::controller(RefundController::class)->prefix('refund')->group(function () {
            Route::get('list', 'list');
            Route::get('refund-details', 'refund_details');
            Route::post('refund-status-update', 'refund_status_update');
        });

        Route::group(['prefix' => 'shipping'], function () {
            Route::controller(shippingController::class)->group(function () {
                Route::get('get-shipping-method', 'get_shipping_type');
                Route::get('selected-shipping-method', 'selected_shipping_type');
                Route::get('all-category-cost', 'all_category_cost');
                Route::post('set-category-cost', 'set_category_cost');
            });
        });

        Route::group(['prefix' => 'shipping-method'], function () {
            Route::controller(ShippingMethodController::class)->group(function () {
                Route::get('list', 'list');
                Route::post('add', 'store');
                Route::get('edit/{id}', 'edit');
                Route::put('status', 'status_update');
                Route::put('update/{id}', 'update');
                Route::delete('delete/{id}', 'delete');
            });
        });

        Route::group(['prefix' => 'messages'], function () {
            Route::controller(VendorChatController::class)->group(function () {
                Route::get('list/{type}', 'list');
                Route::get('get-message/{type}/{id}', 'get_message');
                Route::post('send/{type}', 'send_message');
                Route::get('search/{type}', 'search');
            });
        });

        Route::group(['prefix' => 'auth', 'namespace' => 'auth'], function () {
            Route::post('login', [LoginController::class, 'login']);
            Route::controller(ForgotPasswordController::class)->group(function () {
                Route::post('forgot-password', 'reset_password_request');
                Route::post('verify-otp', 'otp_verification_submit');
                Route::put('reset-password', 'reset_password_submit');
            });
        });

        Route::group(['prefix' => 'registration', 'namespace' => 'auth'], function () {
            Route::post('/', [RegisterController::class, 'store']);
        });
    });

    Route::controller(PrintStationController::class)->prefix('print-station')->group(function () {
        Route::post('pair', 'pair')->middleware('throttle:5,1,print-station-pair');
        Route::middleware('print_station_auth')->group(function () {
            Route::post('jobs/next', 'claimNextJob');
            Route::post('jobs/{id}/result', 'recordResult')->whereNumber('id');
        });
    });

    Route::group(['prefix' => 'delivery-man', 'namespace' => 'delivery_man'], function () {

        Route::group(['prefix' => 'auth', 'namespace' => 'auth'], function () {
            Route::controller(DeliveryManLoginController::class)->group(function () {
                Route::post('login', 'login');
                Route::post('forgot-password', 'reset_password_request');
                Route::post('verify-otp', 'otp_verification_submit');
                Route::post('reset-password', 'reset_password_submit');
            });
        });

        Route::group(['middleware' => ['delivery_man_auth', 'actch:deliveryman_app']], function () {
            Route::controller(DeliveryManController::class)->group(function () {
                Route::put('language-change', 'language_change');
                Route::put('is-online', 'is_online');
                Route::get('info', 'info');
                Route::post('distance-api', 'distance_api');
                Route::get('current-orders', 'get_current_orders');
                Route::get('all-orders', 'get_all_orders');
                Route::post('record-location-data', 'record_location_data');
                Route::post('record-day-location', 'record_day_location');
                Route::get('order-delivery-history', 'get_order_history');
                Route::put('update-order-status', 'update_order_status');
                Route::put('update-expected-delivery', 'update_expected_delivery');
                Route::put('update-payment-status', 'order_payment_status_update');
                Route::put('mark-order-paid', 'markOrderPaid');
                Route::put('mark-order-unpaid', 'markOrderUnpaid');
                Route::post('whatsapp-confirmation-sent', 'whatsAppConfirmationSent');
                Route::put('order-update-is-pause', 'order_update_is_pause');
                Route::get('order-item', 'getOrderItem');
                Route::get('order-details', 'get_order_details');
                Route::get('last-location', 'get_last_location');
                Route::put('update-fcm-token', 'update_fcm_token');

                Route::get('delivery-wise-earned', 'delivery_wise_earned');
                Route::get('order-list-by-date', 'order_list_date_filter');
                Route::get('search', 'search');
                Route::get('profile-dashboard-counts', 'profile_dashboard_counts');
                Route::post('change-status', 'change_status');
                Route::put('update-info', 'update_info');
                Route::put('bank-info', 'bank_info');
                Route::get('review-list', 'review_list');
                Route::put('save-review', 'is_saved');
                Route::get('collected_cash_history', 'collected_cash_history');
                Route::get('emergency-contact-list', 'emergency_contact_list');
                Route::get('notifications', 'get_all_notification');
                Route::post('verify-order-delivery-otp', 'verify_order_delivery_otp');
                Route::post('resend-verification-code', 'resend_verification_code');
                Route::post('order-delivery-verification', 'order_delivery_verification');
            });

            Route::controller(DeliveryManOrderActionController::class)->middleware('delivery_man_role:delivery_man')->group(function () {
                Route::put('postpone-order', 'postpone');
                Route::put('cancel-order', 'cancel');
                Route::post('order-note', 'addNote');
            });

            Route::get('route', [DeliveryManRouteController::class, 'getRoute'])->middleware('delivery_man_role:delivery_man');

            Route::get('order-notes', [OrderNotesFeedController::class, 'getNotes']);
            Route::get('weekly-bonus', [WeeklyBonusController::class, 'getLeaderboard'])->middleware('delivery_man_role:delivery_man,admin');

            Route::group(['prefix' => 'staff'], function () {
                Route::controller(AppPromotionController::class)->prefix('app-promotion')->middleware('delivery_man_role:admin')->group(function () {
                    Route::get('/', 'getCustomers');
                    Route::put('mark-sent', 'markSent');
                    Route::put('result', 'updateResult');
                });

                Route::controller(AdsBalanceController::class)->prefix('ads-balance')->middleware('delivery_man_role:admin')->group(function () {
                    Route::get('/', 'getBalance');
                    Route::get('statistics', 'getStatistics');
                    Route::post('check', 'check');
                    Route::post('record', 'record');
                    Route::post('test', 'sendTestNotification');
                });

                Route::controller(FinanceController::class)->prefix('finance')->middleware('delivery_man_role:admin')->group(function () {
                    Route::get('profit', 'getProfit');
                    Route::get('expenses', 'getExpenses');
                    Route::post('expenses', 'addExpense');
                    Route::put('expenses/{id}', 'updateExpense')->whereNumber('id');
                    Route::delete('expenses/{id}', 'deleteExpense')->whereNumber('id');
                    Route::delete('recurring-expenses/{id}', 'stopRecurringExpense')->whereNumber('id');
                    Route::get('product-costs', 'getProductCosts');
                    Route::post('product-costs/estimate-missing', 'estimateMissingCosts');
                    Route::delete('product-costs/estimated', 'clearEstimatedCosts');
                    Route::put('product-costs/{productId}', 'setProductCost')->whereNumber('productId');
                });

                Route::controller(CashBoxController::class)->prefix('finance/cash-box')->middleware('delivery_man_role:admin')->group(function () {
                    Route::get('/', 'getCashBox');
                    Route::post('movements', 'addMovement');
                    Route::delete('movements/{id}', 'deleteMovement')->whereNumber('id');
                    Route::post('transfers', 'addTransfer');
                    Route::post('counts', 'addCount');
                    Route::post('custody', 'moveCustody');
                    Route::get('handovers', 'getHandovers');
                    Route::post('handovers', 'receiveHandover');
                    Route::get('reminder', 'getReminder');
                    Route::post('reminder/stop', 'stopReminder');
                });

                Route::controller(QuickExpenseController::class)->prefix('finance')->middleware('delivery_man_role:admin')->group(function () {
                    Route::get('quick-expense', 'getOverview');
                    Route::post('expense-receipts', 'addReceipt');
                    Route::delete('expense-receipts/{id}', 'deleteReceipt')->whereNumber('id');
                });

                Route::controller(SupplierController::class)->prefix('finance')->middleware('delivery_man_role:admin')->group(function () {
                    Route::get('suppliers', 'getSuppliers');
                    Route::post('suppliers', 'saveSupplier');
                    Route::get('suppliers/{id}', 'getSupplier')->whereNumber('id');
                    Route::put('suppliers/{id}', 'saveSupplier')->whereNumber('id');
                    Route::delete('suppliers/{id}', 'deleteSupplier')->whereNumber('id');
                    Route::post('suppliers/{id}/invoices', 'addInvoice')->whereNumber('id');
                    Route::post('suppliers/{id}/payments', 'addPayment')->whereNumber('id');
                    Route::delete('supplier-invoices/{id}', 'deleteInvoice')->whereNumber('id');
                });

                Route::controller(DeliveryManRouteController::class)->prefix('delivery-man-route')->middleware('delivery_man_role:admin,customer_service,warehouse_supervisor')->group(function () {
                    Route::get('/', 'getRoute');
                    Route::put('/', 'arrangeStops');
                });

                Route::controller(StaffPlaceController::class)->prefix('places')->middleware(['delivery_man_role:admin,customer_service', 'throttle:60,1'])->group(function () {
                    Route::get('/', 'search');
                    Route::get('point', 'getPoint');
                });

                Route::controller(StaffWarehouseController::class)->middleware('delivery_man_role:admin,customer_service,warehouse_supervisor')->group(function () {
                    Route::get('shortages', 'getShortages');
                    Route::get('available-stock', 'getAvailableStock');
                    Route::get('missing-goods', 'getMissingGoods');
                });

                Route::controller(ReceiptPrintController::class)->prefix('receipt-printing')->middleware('delivery_man_role:admin,customer_service,warehouse_supervisor')->group(function () {
                    Route::post('/', 'printReceipts');
                    Route::get('jobs', 'getJobs');
                    Route::get('station', 'getStation');
                    Route::post('pairing-code', 'createPairingCode')->middleware('delivery_man_role:admin');
                    Route::delete('station', 'disconnectStation')->middleware('delivery_man_role:admin');
                });

                Route::controller(StaffOrderController::class)->group(function () {
                    Route::get('order-details', 'getOrderDetails');
                    Route::get('order-invoice', 'getOrderInvoice');

                    Route::group(['middleware' => ['delivery_man_role:admin,customer_service,warehouse_supervisor']], function () {
                        Route::get('orders', 'getOrders');
                        Route::put('update-order-status', 'updateOrderStatus');
                        Route::put('update-order-ranks', 'updateOrderRanks');
                        Route::get('delivery-men', 'getDeliveryMen');
                        Route::put('assign-delivery-man', 'assignDeliveryMan');
                    });

                    Route::get('delivery-man-location', 'getDeliveryManLocation')->middleware('delivery_man_role:admin');

                    Route::group(['middleware' => ['delivery_man_role:admin,customer_service']], function () {
                        Route::put('order-contact', 'recordCustomerContact');
                        Route::put('update-scheduled-for', 'updateScheduledFor');
                        Route::put('update-location-link', 'updateLocationLink');
                        Route::put('update-delivery-period', 'updateDeliveryPeriod');
                        Route::put('update-governorate', 'updateGovernorate');
                        Route::put('update-easy-orders-order', 'updateEasyOrdersOrder');
                        Route::get('edit-products', 'getEditProducts');
                        Route::post('edit-order-preview', 'previewOrderEdit');
                        Route::put('update-order', 'updateOrder');
                        Route::post('create-order', 'createOrder');
                        Route::post('exchange-order', 'exchangeOrder');
                        Route::put('update-payment-status', 'updatePaymentStatus');

                        Route::get('dashboard-stats', 'getDashboardStats')->middleware('delivery_man_role:admin');
                        Route::get('order-activity', 'getOrderActivity')->middleware('delivery_man_role:admin');
                    });
                });
            });

            Route::controller(WithdrawController::class)->group(function () {
                Route::post('withdraw-request', 'sendWithdrawRequest');
                Route::get('withdraw-list-by-approved', 'getWithdrawListByApproved');
            });

            Route::group(['prefix' => 'messages'], function () {
                Route::controller(DeliveryChatController::class)->group(function () {
                    Route::get('list/{type}', 'list');
                    Route::get('get-message/{type}/{id}', 'get_message');
                    Route::post('send-message/{type}', 'send_message');
                    Route::get('search/{type}', 'search');
                });
            });
        });

    });
});

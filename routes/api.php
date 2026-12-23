<?php

use App\Http\Controllers\UserController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\BrandController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProductImageController;
use App\Http\Controllers\ShopController;
use App\Http\Controllers\CartController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\DeliveryAddressController;
use App\Http\Controllers\WishListController;
use App\Http\Controllers\BannerController;
use App\Http\Controllers\AttributeController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ProductAttributeController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\AdminDashboardReportController;
use App\Http\Controllers\OnlinePaymentController;
use App\Http\Controllers\ProductDiscountController;
use App\Http\Middleware\ApiTokenAuth;
use App\Http\Controllers\UploadController;
use App\Http\Controllers\RelatedProductController;
use App\Http\Controllers\ReviewController;
use App\Http\Controllers\DeliveryController;
use App\Http\Controllers\TransactionController;
use App\Http\Controllers\WebsiteSettingController;
use App\Http\Controllers\ShippingCostController;
use App\Http\Controllers\SMSController;
use App\Http\Controllers\BankAccountSellerController;
use App\Http\Controllers\OrderStatusController;
use App\Http\Controllers\ErrorLogController;
use App\Http\Controllers\LoginSuccessLogController;
use App\Http\Controllers\FirebaseNotificationController;
use App\Http\Controllers\SubscriptionPackageController;
use App\Http\Controllers\SellerStoreCategoryController;
use App\Http\Controllers\SellerStoreProductController;
use App\Http\Controllers\SellerMediaMarketplaceController;
use App\Http\Controllers\StoreQrKitController;
use App\Http\Controllers\AdminMediaMarketplaceController;
use App\Http\Controllers\AdminCatalogController;
use App\Http\Controllers\CustomerPreferenceStoreController;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\StoreQrController;
use App\Http\Controllers\SellerCartController;
use App\Http\Controllers\CustomerBakiController;
use App\Http\Controllers\StoreCashLogController;
use App\Http\Controllers\McpController;
use App\Http\Controllers\McpOAuthController;

// Authentication endpoints hlw
Route::post('/auth/login', [AuthController::class, 'login'])->withoutMiddleware('token');
Route::post('/auth/login-seller', [AuthController::class, 'loginSeller'])->withoutMiddleware('token');
Route::post('/auth/login-otp', [AuthController::class, 'loginWithOtp'])->withoutMiddleware('token');
Route::post('/auth/logout', [AuthController::class, 'logout']);
Route::post('/auth/change-password', [AuthController::class, 'changePassword']);
Route::get('/auth/tokens', [AuthController::class, 'listTokens']);
Route::delete('/auth/tokens/{id}', [AuthController::class, 'revokeToken']);
Route::prefix('users')->group(function () {
    Route::post('/create', [UserController::class, 'createUser'])->withoutMiddleware('token');


    
    Route::post('/create-seller', [UserController::class, 'createSeller'])->withoutMiddleware('token');
    Route::post('/create-delivery-man', [UserController::class, 'createDeliveryMan']);
    Route::post('/add-delivery-man', [UserController::class, 'createDeliveryMan']);
    Route::get('/check-referral-code', [UserController::class, 'checkReferralCode'])->withoutMiddleware('token');
    Route::post('/change-password', [AuthController::class, 'changePassword']);
    Route::get('/list', [UserController::class, 'listUsers']);
    Route::get('/customers', [UserController::class, 'getCustomers']);
    Route::get('/vendors', [UserController::class, 'getVendors']);
    Route::get('/delivery-men', [UserController::class, 'getDeliveryMan']);
    Route::get('/delivery-men/shop/{shopId}', [UserController::class, 'getDeliveryMan']);
    Route::get('/shop/{shopId}/delivery-men', [UserController::class, 'getDeliveryMan']);
    Route::get('/admins', [UserController::class, 'getAdmins']);
    Route::get('/admin-list', [UserController::class, 'getAdmins']);
    Route::get('/seller-profile', [UserController::class, 'getSellerProfile'])->withoutMiddleware('token');
    Route::get('/seller-profile/{id}', [UserController::class, 'getSellerProfile'])->withoutMiddleware('token');
    Route::get('/details/{id}', [UserController::class, 'getUserDetails']);
    Route::match(['put', 'post'], '/update/{id}', [UserController::class, 'updateUser']);
    Route::patch('/ban/{id}', [UserController::class, 'banUser']);
    Route::patch('/unban/{id}', [UserController::class, 'unbanUser']);
    Route::match(['patch', 'post', 'put'], '/toggle-must-buy-package/{id}', [UserController::class, 'toggleMustBuyPackage']);
    Route::match(['patch', 'post', 'put'], '/{id}/must-buy-package', [UserController::class, 'toggleMustBuyPackage']);
    Route::delete('/delete/{id}', [UserController::class, 'deleteUser']);
    Route::delete('/delete-seller/{id}', [UserController::class, 'deleteSeller']);
});

Route::prefix('customer')->group(function () {
    Route::get('/buy-again', [ProductController::class, 'getBuyAgainProducts']);
});

Route::prefix('delivery-men')->group(function () {
    Route::get('/list', [UserController::class, 'getDeliveryMan']);
    Route::get('/shop/{shopId}', [UserController::class, 'getDeliveryMan']);
    Route::post('/create', [UserController::class, 'createDeliveryMan']);
    Route::post('/add', [UserController::class, 'createDeliveryMan']);
});

Route::prefix('categories')->group(function () {
    Route::post('/create', [CategoryController::class, 'createCategory']);
    Route::get('/list', [CategoryController::class, 'listCategories'])->withoutMiddleware('token');
    Route::get('/category/info', [CategoryController::class, 'getCategoryInfo'])->withoutMiddleware('token');
    Route::get('/with-children', [CategoryController::class, 'getCategoryWithAllChildren'])->withoutMiddleware('token');
    Route::get('/details/{id}', [CategoryController::class, 'getCategoryDetails'])->withoutMiddleware('token');
    Route::get('/children/{id}', [CategoryController::class, 'getCategoryChildren'])->withoutMiddleware('token');
    Route::match(['put', 'post'], '/update/{id}', [CategoryController::class, 'updateCategory']);

    Route::delete('/delete/{id}', [CategoryController::class, 'deleteCategory']);
});

Route::prefix('public/stores')->group(function () {
    Route::get('/{slug}/availability', [ShopController::class, 'storefrontAvailability'])->withoutMiddleware('token');
    Route::get('/{slug}/categories', [CategoryController::class, 'publicStoreCategories'])->withoutMiddleware('token');
});

Route::prefix('brands')->group(function () {
    Route::post('/create', [BrandController::class, 'createBrand']);
    Route::get('/list', [BrandController::class, 'listBrands'])->withoutMiddleware('token');
    Route::get('/details/{id}', [BrandController::class, 'getBrandDetails']);
    Route::put('/update/{id}', [BrandController::class, 'updateBrand']);
    Route::delete('/delete/{id}', [BrandController::class, 'deleteBrand']);
});

Route::prefix('subscription-packages')->group(function () {
    Route::get('/', [SubscriptionPackageController::class, 'index'])->withoutMiddleware('token');
    Route::get('/reports', [ReportController::class, 'subscriptionReport']);
    Route::get('/slug/{slug}', [SubscriptionPackageController::class, 'detailsBySlug'])->withoutMiddleware('token');
    Route::get('/{id}', [SubscriptionPackageController::class, 'details'])->withoutMiddleware('token');
    Route::post('/create', [SubscriptionPackageController::class, 'create']);
    Route::put('/update/{id}', [SubscriptionPackageController::class, 'update']);
    Route::patch('/inactive/{id}', [SubscriptionPackageController::class, 'inactive']);
    Route::delete('/delete/{id}', [SubscriptionPackageController::class, 'delete']);
});

Route::prefix('products')->group(function () {
    Route::post('/create', [ProductController::class, 'createProduct']);
    Route::post('/duplicate/{id}', [ProductController::class, 'duplicateProductById']);
    Route::get('/seller-featured-by-product', [ProductController::class, 'getSellerFeaturedByProduct'])->withoutMiddleware('token');
    Route::post('/images/upload/{productId}', [ProductController::class, 'productImageUpload']);
    Route::get('/images/{productId}', [ProductImageController::class, 'getProductImages'])->withoutMiddleware('token');
    Route::get('/list', [ProductController::class, 'listProducts'])->withoutMiddleware('token');;
    Route::get('/admin/list', [ProductController::class, 'listProductsForAdmin'])->withoutMiddleware('token');;
    Route::get('/list/inactive', [ProductController::class, 'listInactiveProducts'])->withoutMiddleware('token');;
    Route::get('/category/wise', [ProductController::class, 'listCategoryProducts'])->withoutMiddleware('token');;
    Route::get('/list/featured', [ProductController::class, 'listFeaturedProducts'])->withoutMiddleware('token');;
    Route::get('/list/today-deal', [ProductController::class, 'listTodayDealProducts'])->withoutMiddleware('token');;
    Route::get('/list/hot-deal', [ProductController::class, 'listHotDealProducts'])->withoutMiddleware('token');
    Route::get('/hot-deals', [ProductController::class, 'listHotDealProducts'])->withoutMiddleware('token');
    Route::get('/list/buy-again', [ProductController::class, 'getBuyAgainProducts']);
    Route::get('/list/stock-out', [ProductController::class, 'listStockOutProducts'])->withoutMiddleware('token');
    Route::get('/brand/{brandId}', [ProductController::class, 'getProductsByBrand'])->withoutMiddleware('token');
    Route::get('/details/{identifier}', [ProductController::class, 'getProductDetails'])->withoutMiddleware('token');;
    Route::post('/update/{id}', [ProductController::class, 'updateProduct']);
    Route::delete('/delete/{id}', [ProductController::class, 'deleteProduct']);
    // Images
    Route::post('/images/add/{id}', [ProductController::class, 'addProductImage']);
    Route::delete('/images/delete/{imageId}', [ProductController::class, 'deleteProductImage']);
});


Route::prefix('shops')->group(function () {
    Route::post('/create', [ShopController::class, 'createShop']);
    Route::get('/list', [ShopController::class, 'listShops'])->withoutMiddleware('token');
    Route::get('/find-by-code/{code}', [ShopController::class, 'findShopByCode'])->withoutMiddleware('token');
    Route::get('/{id}/product-limit-report', [ShopController::class, 'productLimitReport']);
    Route::get('/details/{id}', [ShopController::class, 'getShopDetails'])->withoutMiddleware('token');;
    Route::get('/products/{id}', [ShopController::class, 'getShopProducts'])->withoutMiddleware('token');;
    Route::post('/update/{id}', [ShopController::class, 'updateShop']);
    Route::patch('/status/{id}', [ShopController::class, 'updateShopStatus']);
    Route::delete('/delete/{id}', [ShopController::class, 'deleteShop']);
});

Route::prefix('stores')->group(function () {
    Route::get('/{storeId}/subscription', [SubscriptionPackageController::class, 'storeCurrentSubscription']);
    Route::post('/{storeId}/subscription/subscribe', [SubscriptionPackageController::class, 'subscribe']);
    Route::post('/{storeId}/subscription/assign', [SubscriptionPackageController::class, 'assignToStore']);
});

Route::prefix('seller/challenges')->group(function () {
    Route::post('/', [\App\Http\Controllers\RewardRaceController::class, 'createChallenge']);
    Route::get('/', [\App\Http\Controllers\RewardRaceController::class, 'getSellerChallenges']);
    Route::get('/{id}/participants', [\App\Http\Controllers\RewardRaceController::class, 'getChallengeLeaderboard']);
    Route::get('/{id}/statistics', [\App\Http\Controllers\RewardRaceController::class, 'getChallengeStatistics']);
    Route::patch('/{id}/status', [\App\Http\Controllers\RewardRaceController::class, 'toggleChallengeStatus']);
    Route::delete('/{id}', [\App\Http\Controllers\RewardRaceController::class, 'deleteChallenge']);
});

Route::prefix('customer')->group(function () {
    Route::get('/shops/{store_slug}/challenge', [\App\Http\Controllers\RewardRaceController::class, 'getActiveChallenge']);
    Route::get('/challenges/my', [\App\Http\Controllers\RewardRaceController::class, 'getMyChallenges']);
    Route::post('/challenges/{id}/join', [\App\Http\Controllers\RewardRaceController::class, 'joinChallenge']);
    Route::post('/rewards/{claimId}/claim', [\App\Http\Controllers\RewardRaceController::class, 'claimReward']);
});

Route::prefix('customer-preferences-store')->group(function () {
    Route::post('/add-seller-preference', [CustomerPreferenceStoreController::class, 'addSellerPreference']);
    Route::post('/add-customer-preference', [CustomerPreferenceStoreController::class, 'addCustomerPreference']);
    Route::get('/customers-by-seller/{sellerId?}', [CustomerPreferenceStoreController::class, 'getCustomerBySeller']);
    Route::get('/sellers-by-customer/{customerUserId?}', [CustomerPreferenceStoreController::class, 'getSellerByCustomer']);
    Route::delete('/remove', [CustomerPreferenceStoreController::class, 'removePreference']);
    Route::post('/set-active', [CustomerPreferenceStoreController::class, 'setActivePreference']);
    Route::get('/relation/{storeId}', [CustomerPreferenceStoreController::class, 'getCustomerStoreRelation']);
});

Route::prefix('chat')->group(function () {
    Route::get('/admin/report', [ChatController::class, 'chatReport']);
    Route::get('/unread-count', [ChatController::class, 'unreadCount']);
    Route::get('/conversations', [ChatController::class, 'conversations']);
    Route::post('/conversations', [ChatController::class, 'openConversation']);
    Route::get('/conversations/{id}', [ChatController::class, 'conversation']);
    Route::get('/conversations/{id}/messages', [ChatController::class, 'messages']);
    Route::post('/conversations/{id}/messages', [ChatController::class, 'sendMessage']);
    Route::post('/messages/{id}/read', [ChatController::class, 'markMessageRead']);
    Route::post('/conversations/{id}/read', [ChatController::class, 'markConversationRead']);
});
Route::prefix('notifications')->group(function () {
    Route::get('/', [NotificationController::class, 'index']);
    Route::get('/unread-count', [NotificationController::class, 'unreadCount']);
    Route::get('/orders/{orderId}', [NotificationController::class, 'orderNotifications']);
    Route::post('/orders/{orderId}/read', [NotificationController::class, 'markOrderRead']);
    Route::post('/{notificationId}/read', [NotificationController::class, 'markRead']);
    Route::post('/read-all', [NotificationController::class, 'markAllRead']);
});
Route::prefix('seller/stores/{storeId}/categories')->group(function () {
    Route::get('/marketplace', [SellerStoreCategoryController::class, 'marketplace']);
    Route::post('/toggle', [SellerStoreCategoryController::class, 'toggle']);
    Route::post('/sync', [SellerStoreCategoryController::class, 'sync']);
});

Route::prefix('seller/stores/{storeId}')->group(function () {
    Route::get('/product-catalog', [SellerStoreProductController::class, 'catalog']);
    Route::get('/product-catalog/info', [SellerStoreProductController::class, 'catalogInfo']);
    Route::post('/products/add-from-catalog', [SellerStoreProductController::class, 'addFromCatalog']);
    Route::get('/products', [SellerStoreProductController::class, 'index']);
    Route::get('/products/details/{storeProductId}', [SellerStoreProductController::class, 'showStoreProductDetails']);
    Route::put('/products/update/{storeProductId}', [SellerStoreProductController::class, 'update']);
    Route::delete('/products/remove/{storeProductId}', [SellerStoreProductController::class, 'remove']);

    // POS Multi-Counter Cart System
    Route::get('/pos/cart', [SellerCartController::class, 'getActiveCart']);
    Route::post('/pos/cart/items/add', [SellerCartController::class, 'addItem']);
    Route::put('/pos/cart/items/update/{itemId}', [SellerCartController::class, 'updateItem']);
    Route::delete('/pos/cart/items/remove/{itemId}', [SellerCartController::class, 'removeItem']);
    Route::post('/pos/cart/hold', [SellerCartController::class, 'holdCart']);
    Route::get('/pos/cart/held-list', [SellerCartController::class, 'listHeldCarts']);
    Route::post('/pos/cart/resume', [SellerCartController::class, 'resumeCart']);
    Route::post('/pos/cart/checkout', [SellerCartController::class, 'checkoutCart']);

    // Customer Baki Khata & Due Management System
    Route::post('/baki/collect', [CustomerBakiController::class, 'collectPayment']);
    Route::post('/baki/quick-add', [CustomerBakiController::class, 'quickAddBaki']);
    Route::get('/baki/customer/{customerId}', [CustomerBakiController::class, 'getCustomerLedger']);
    Route::get('/baki/summary', [CustomerBakiController::class, 'getStoreBakiSummary']);
    Route::post('/baki/orders/{orderId}/mark', [CustomerBakiController::class, 'markOrderAsBaki']);

    // Cash Logs & Drawer Adjustments
    Route::post('/cash-logs/opening', [StoreCashLogController::class, 'setOpeningCash']);
    Route::post('/cash-logs/quick-cash', [StoreCashLogController::class, 'addQuickCash']);
    Route::post('/cash-logs/expense', [StoreCashLogController::class, 'addExpense']);
    Route::post('/cash-logs/withdrawal', [StoreCashLogController::class, 'addOwnerWithdrawal']);
    Route::post('/cash-logs/deposit', [StoreCashLogController::class, 'addOwnerDeposit']);
    Route::post('/cash-logs/closing', [StoreCashLogController::class, 'setClosingCash']);
    Route::post('/cash-logs/carry-forward', [StoreCashLogController::class, 'carryForwardCash']);
    Route::post('/cash-logs/adjust-drawer', [StoreCashLogController::class, 'adjustDrawer']);

    // Financial & Cash Flow Summary Report
    Route::get('/reports/summary', [ReportController::class, 'shopSummary']);

    // Pending Order Count
    Route::get('/orders/pending-count', [OrderController::class, 'getPendingOrderCount']);
});

Route::prefix('stores/{storeId}/qr')->group(function () {
    Route::get('/app', [StoreQrController::class, 'appQr']);
    Route::get('/payload', [StoreQrController::class, 'payload']);
});

Route::prefix('seller/media-marketplace')->group(function () {
    Route::get('/categories', [SellerMediaMarketplaceController::class, 'categories']);
    Route::get('/resources', [SellerMediaMarketplaceController::class, 'resources']);
    Route::get('/resources/{id}', [SellerMediaMarketplaceController::class, 'resourceDetails']);
});

Route::post('seller/stores/{storeId}/branding', [ShopController::class, 'updateBranding']);

Route::prefix('seller/stores/{storeId}/qr-kit')->group(function () {
    Route::get('/', [StoreQrKitController::class, 'info']);
    Route::post('/orders', [StoreQrKitController::class, 'order']);
});

Route::prefix('admin/qr-kit-orders')->group(function () {
    Route::get('/', [StoreQrKitController::class, 'adminIndex']);
    Route::put('/{id}/status', [StoreQrKitController::class, 'adminUpdateStatus']);
});

Route::prefix('seller/stores/{storeId}/media-orders')->group(function () {
    Route::post('/', [SellerMediaMarketplaceController::class, 'createOrder']);
    Route::get('/', [SellerMediaMarketplaceController::class, 'orders']);
    Route::get('/{orderId}', [SellerMediaMarketplaceController::class, 'orderDetails']);
    Route::post('/{orderId}/pay', [SellerMediaMarketplaceController::class, 'pay']);
    Route::post('/{orderId}/revisions', [SellerMediaMarketplaceController::class, 'requestRevision']);
    Route::post('/{orderId}/approve', [SellerMediaMarketplaceController::class, 'approve']);
});

Route::prefix('admin/catalog')->group(function () {
    Route::get('/', [AdminCatalogController::class, 'index']);
    Route::get('/source-ids', [AdminCatalogController::class, 'sourceIds']);
    Route::post('/from-products', [AdminCatalogController::class, 'addFromProducts']);
    Route::put('/{id}', [AdminCatalogController::class, 'update'])->whereNumber('id');
});

Route::prefix('admin/media-marketplace')->group(function () {
    Route::get('/categories', [AdminMediaMarketplaceController::class, 'categories']);
    Route::post('/categories', [AdminMediaMarketplaceController::class, 'createCategory']);
    Route::put('/categories/{id}', [AdminMediaMarketplaceController::class, 'updateCategory']);
    Route::delete('/categories/{id}', [AdminMediaMarketplaceController::class, 'deleteCategory']);

    Route::get('/resources', [AdminMediaMarketplaceController::class, 'resources']);
    Route::post('/resources', [AdminMediaMarketplaceController::class, 'createResource']);
    Route::get('/resources/{id}', [AdminMediaMarketplaceController::class, 'resourceDetails']);
    Route::put('/resources/{id}', [AdminMediaMarketplaceController::class, 'updateResource']);
    Route::delete('/resources/{id}', [AdminMediaMarketplaceController::class, 'deleteResource']);

    Route::get('/orders', [AdminMediaMarketplaceController::class, 'orders']);
    Route::get('/orders/{id}', [AdminMediaMarketplaceController::class, 'orderDetails']);
    Route::put('/orders/{id}/status', [AdminMediaMarketplaceController::class, 'updateOrderStatus']);
    Route::post('/orders/{id}/deliverables', [AdminMediaMarketplaceController::class, 'addDeliverable']);
});



Route::prefix('carts')->group(function () {
    Route::get('/active/{userId}', [CartController::class, 'getActiveCart']);

    Route::post('/items/add', [CartController::class, 'addItemToCart']);
    Route::put('/items/update/{itemId}', [CartController::class, 'updateCartItemQty']);
    Route::delete('/items/delete/{itemId}', [CartController::class, 'removeCartItem']);

    Route::delete('/clear/{userId}', [CartController::class, 'clearCart']);
});





Route::prefix('orders')->group(function () {
    Route::post('/checkout', [OrderController::class, 'checkout']);

    Route::get('/pending-count/{shopId?}', [OrderController::class, 'getPendingOrderCount'])->withoutMiddleware('token');
    Route::get('/list/{userId}', [OrderController::class, 'listOrdersByUser']);
    Route::get('/all/orders', [OrderController::class, 'allOrders']);
    Route::get('/orderstatus', [OrderStatusController::class, 'listOrderStatuses']);

    // Completed orders
    Route::get('/completed', [OrderController::class, 'completedOrders']);
    Route::get('/completed/{userId}', [OrderController::class, 'completedOrdersByUser']);

    // Shop orders (via shops.user_id -> order_items.shop_id)
    Route::get('/shop/{userId}', [OrderController::class, 'listOrdersByShop']);
    Route::get('/store/{shopId}/list', [OrderController::class, 'listOrdersForStore']);
    Route::get('/shop/{shopId}/report', [OrderController::class, 'shopOrderReport']);
    Route::get('/shop/{shopId}/check/{orderId}', [OrderController::class, 'checkShopOrder']);
    Route::get('/shop/{shopId}/user/{userId}', [OrderController::class, 'listOrdersByShopAndUser']);
    Route::get('/user-orders-by-shop', [OrderController::class, 'listOrdersByShopAndUser']);

    Route::get('/details/{id}', [OrderController::class, 'getOrderDetails']);

    Route::patch('/inactive/{id}', [OrderController::class, 'inactiveOrder']);
    Route::patch('/status/{id}', [OrderController::class, 'updateOrderStatus']);

    // Item status update (for vendor/admin workflows)
    Route::patch('/item/status/{id}', [OrderController::class, 'updateOrderItemStatus']);
});

Route::prefix('addresses')->group(function () {
    Route::post('/add', [DeliveryAddressController::class, 'addDeliveryAddress']);
    Route::get('/user/{userId}', [DeliveryAddressController::class, 'getAddressByUser']);
  
    Route::delete('/delete/{id}', [DeliveryAddressController::class, 'deleteAddress']);
    Route::patch('/inactive/{id}', [DeliveryAddressController::class, 'inactiveAddress']);
    Route::put('/update/{id}', [DeliveryAddressController::class, 'updateAddress']);
});

Route::prefix('bank-accounts')->group(function () {
    Route::post('/add', [BankAccountSellerController::class, 'addBankAccount']);
    Route::get('/user/{userId}', [BankAccountSellerController::class, 'getAccountByUserId']);
});

Route::prefix('locations')->group(function () {
    Route::get('/divisions', [DeliveryAddressController::class, 'getDivisions'])->withoutMiddleware('token');
    Route::get('/districts/{divisionId}', [DeliveryAddressController::class, 'getDistrictsByDivision'])->withoutMiddleware('token');
    Route::get('/upazilas/{districtId}', [DeliveryAddressController::class, 'getUpazilasByDistrict'])->withoutMiddleware('token');
});


// Wishlist endpoints
Route::prefix('wishlists')->group(function () {
    Route::post('/add', [WishListController::class, 'addWishProduct']);
    Route::get('/list/{userId}', [WishListController::class, 'getWishList']);
    Route::delete('/delete/{id}', [WishListController::class, 'deleteWishedProduct']);
});

// Related products endpoints
Route::prefix('related-products')->group(function () {
    Route::post('/add', [RelatedProductController::class, 'addRelatedProduct']);
    Route::get('/list/{productId}', [RelatedProductController::class, 'getRelatedProduct'])->withoutMiddleware('token');
    Route::delete('/remove/{id}', [RelatedProductController::class, 'remove']);
});

// Review endpoints
Route::prefix('reviews')->group(function () {
    Route::post('/add', [ReviewController::class, 'addReview']);
    Route::get('/list', [ReviewController::class, 'getAllReview']);
    Route::get('/product/{productId}', [ReviewController::class, 'getReviewByProduct'])->withoutMiddleware('token');
    Route::get('/shop/{shopId}', [ReviewController::class, 'getReviewByShop'])->withoutMiddleware('token');
    Route::get('/user/{userId}', [ReviewController::class, 'getReviewByUser']);
    Route::put('/update-by-user/{id}', [ReviewController::class, 'updateReviewByUser']);
    Route::delete('/remove/{id}', [ReviewController::class, 'removeReview']);
});


// Banner endpoints
Route::prefix('banners')->group(function () {
    Route::post('/add', [BannerController::class, 'addBanner']);
    Route::put('/update/{id}', [BannerController::class, 'updateBanner']);
    Route::get('/list', [BannerController::class, 'listBanners'])->withoutMiddleware('token');
    Route::get('/active', [BannerController::class, 'getActiveBanner'])->withoutMiddleware('token');
    Route::delete('/remove/{id}', [BannerController::class, 'removeBanner']);
});


Route::prefix('attributes')->group(function () {
    Route::post('/create', [AttributeController::class, 'addAttribute']);
    Route::get('/list', [AttributeController::class, 'getAttributes']);
    Route::get('/details/{id}', [AttributeController::class, 'getAttributeWithValues']);
    Route::put('/update/{id}', [AttributeController::class, 'updateAttribute']);
    Route::delete('/delete/{id}', [AttributeController::class, 'deleteAttribute']);

    // Attribute Values
    Route::post('/values/create', [AttributeController::class, 'addAttributeValue']);
    Route::put('/values/update/{id}', [AttributeController::class, 'updateAttributeValue']);
    Route::delete('/values/delete/{id}', [AttributeController::class, 'deleteAttributeValue']);
});

Route::prefix('product-attributes')->group(function () {
    Route::post('/create', [ProductAttributeController::class, 'create']);
    Route::get('/list', [ProductAttributeController::class, 'list']);
    Route::get('/details/{id}', [ProductAttributeController::class, 'details']);
    Route::put('/update/{id}', [ProductAttributeController::class, 'update']);
    Route::delete('/delete/{id}', [ProductAttributeController::class, 'delete']);
});

Route::prefix('reports')->group(function () {
    Route::get('/chat', [ChatController::class, 'chatReport']);
    Route::get('/dashboard', [ReportController::class, 'dashboard']);
    // Section-wise admin dashboard reports (admin only)
    Route::get('/admin/orders', [AdminDashboardReportController::class, 'orders']);
    Route::get('/admin/shops', [AdminDashboardReportController::class, 'shops']);
    Route::get('/admin/customers', [AdminDashboardReportController::class, 'customers']);
    Route::get('/admin/subscriptions', [AdminDashboardReportController::class, 'subscriptions']);
    Route::get('/admin/top-shops', [AdminDashboardReportController::class, 'topShops']);
    Route::get('/subscriptions', [ReportController::class, 'subscriptionReport']);
    Route::post('/subscriptions/{paymentId}/verify-payment', [ReportController::class, 'verifySubscriptionPayment']);
    Route::get('/shop/{userId}', [ReportController::class, 'shopReportByUser']);
    Route::get('/shop/sales/{shopId}', [ReportController::class, 'shopSalesReport']);
    Route::get('/shop/{shopId}/summary', [ReportController::class, 'shopSummary']);
    Route::get('/orders/monthly', [ReportController::class, 'orderReportMonthly']);
    Route::get('/today', [ReportController::class, 'todayReport']);
    Route::get('/login-success', [LoginSuccessLogController::class, 'report']);
});

Route::prefix('product-discounts')->group(function () {
    Route::post('/create', [ProductDiscountController::class, 'create']);
    Route::get('/list', [ProductDiscountController::class, 'list']);
    Route::get('/details/{id}', [ProductDiscountController::class, 'details']);
    Route::put('/update/{id}', [ProductDiscountController::class, 'update']);
    Route::delete('/delete/{id}', [ProductDiscountController::class, 'delete']);
});

// Uploads
Route::prefix('uploads')->group(function () {
    Route::post('/image', [UploadController::class, 'uploadImage']);
    Route::get('/list', [UploadController::class, 'listUploads']);
    Route::get('/{id}', [UploadController::class, 'getUpload']);
    Route::delete('/{id}', [UploadController::class, 'deleteUpload']);
});

Route::prefix('deliveries')->group(function () {
    Route::post('/assign', [DeliveryController::class, 'assignDeliveryMan']);
    Route::post('/unassign', [DeliveryController::class, 'unassignDeliveryMan']);
    Route::get('/all/{deliveryManId}', [DeliveryController::class, 'getAllOrderByDeliveryMan']);
    Route::get('/delivered/{deliveryManId}', [DeliveryController::class, 'getDeliveredDelivery']);
    Route::get('/assigned/{deliveryManId}', [DeliveryController::class, 'getAssignedDelivery']);
    Route::get('/completed/{deliveryManId}', [DeliveryController::class, 'getCompletedDelivery']);
    Route::get('/report/{deliveryManId}', [DeliveryController::class, 'getDeliveryManReport']);
});

Route::prefix('transactions')->group(function () {
    Route::get('/credit', [TransactionController::class, 'creditTransaction']);
    Route::get('/debit', [TransactionController::class, 'debitTransaction']);
    Route::get('/report', [TransactionController::class, 'transactionReport']);
    Route::post('/settle/{vendorId}', [TransactionController::class, 'settleAmount']);
});

Route::prefix('website-settings')->group(function () {
    Route::post('/logo', [WebsiteSettingController::class, 'addWebsiteLogo']);
    Route::post('/add', [WebsiteSettingController::class, 'addWebsiteSetting']);
    Route::get('/logo', [WebsiteSettingController::class, 'getLogo'])->withoutMiddleware('token');
    Route::get('/website', [WebsiteSettingController::class, 'getWebsiteSetting'])->withoutMiddleware('token');
});
Route::prefix('shipping-costs')->group(function () {
    Route::post('/set', [ShippingCostController::class, 'setShippingCost']);
    Route::get('/get', [ShippingCostController::class, 'getShippingCost']);
});

Route::prefix('sms')->group(function () {
    Route::post('/send', [SMSController::class, 'sendSms'])->withoutMiddleware('token');;
    Route::post('/verify', [SMSController::class, 'verifyOtp'])->withoutMiddleware('token');;
});

Route::prefix('order-statuses')->group(function () {
    Route::get('/list', [OrderStatusController::class, 'list']);
});

Route::prefix('error-logs')->group(function () {
    Route::get('/product-create', [ErrorLogController::class, 'listProductCreateErrorLogs']);
});

Route::prefix('firebase')->group(function () {
    Route::post('/send-push-notification', [FirebaseNotificationController::class, 'sendPushNotification']);
});



Route::prefix('payments')->group(function () {
    Route::get('/online/list', [OnlinePaymentController::class, 'listOnlinePayments']);
    Route::get('/online/report', [OnlinePaymentController::class, 'onlinePaymentReport']);
    Route::get('/online/{paymentId}/status', [OnlinePaymentController::class, 'paymentStatus'])->whereNumber('paymentId');
    Route::post('/online/{paymentId}/approve-risk', [OnlinePaymentController::class, 'approveSslRiskReview'])->whereNumber('paymentId');
    Route::post('/initiate', [OnlinePaymentController::class, 'initiate']);
    Route::post('/sslcommerz/ipn', [OnlinePaymentController::class, 'sslIpn'])->withoutMiddleware([ApiTokenAuth::class, 'token']);
    Route::get('/sslcommerz/merchant-return', [OnlinePaymentController::class, 'sslMerchantReturn'])
        ->withoutMiddleware([ApiTokenAuth::class, 'token']);
    Route::match(['get', 'post'], '/sslcommerz/merchant/{result}/{merchantTransactionId}', [OnlinePaymentController::class, 'sslReturn'])
        ->whereIn('result', ['success', 'fail', 'cancel'])->where('merchantTransactionId', 'SSL-[a-f0-9]{24}')
        ->withoutMiddleware([ApiTokenAuth::class, 'token']);
    Route::post('/sslcommerz/{result}', [OnlinePaymentController::class, 'sslReturn'])
        ->whereIn('result', ['success', 'fail', 'cancel'])->withoutMiddleware([ApiTokenAuth::class, 'token']);

    Route::post('/aamarpay/initiate', [OnlinePaymentController::class, 'initiate']);
    Route::post('/aamarpay/success', [OnlinePaymentController::class, 'success'])->withoutMiddleware([ApiTokenAuth::class, 'token']);
    Route::post('/aamarpay/fail', [OnlinePaymentController::class, 'fail'])->withoutMiddleware([ApiTokenAuth::class, 'token']);
    Route::post('/aamarpay/cancel', [OnlinePaymentController::class, 'cancel'])->withoutMiddleware([ApiTokenAuth::class, 'token']);
    Route::post('/aamarpay/media-order/verify', [OnlinePaymentController::class, 'verifyMediaOrder'])->withoutMiddleware([ApiTokenAuth::class, 'token']);
    Route::post('/aamarpay/media-order/fail', [OnlinePaymentController::class, 'failMediaOrder'])->withoutMiddleware([ApiTokenAuth::class, 'token']);
    Route::post('/aamarpay/media-order/cancel', [OnlinePaymentController::class, 'cancelMediaOrder'])->withoutMiddleware([ApiTokenAuth::class, 'token']);
    Route::post('/aamarpay/store-order/verify', [OnlinePaymentController::class, 'verifyStoreOrder'])->withoutMiddleware([ApiTokenAuth::class, 'token']);
    Route::post('/aamarpay/store-order/fail', [OnlinePaymentController::class, 'failStoreOrder'])->withoutMiddleware([ApiTokenAuth::class, 'token']);
    Route::post('/aamarpay/store-order/cancel', [OnlinePaymentController::class, 'cancelStoreOrder'])->withoutMiddleware([ApiTokenAuth::class, 'token']);
});

// Claude connector for merchants. It has its own sign-in and read-only tokens.
Route::prefix('mcp')->withoutMiddleware('token')->group(function () {
    Route::match(['get', 'post', 'delete'], '/', [McpController::class, 'handle']);
    Route::get('/authorize', [McpOAuthController::class, 'showAuthorize']);
    Route::post('/authorize', [McpOAuthController::class, 'authorizeMerchant']);
    Route::post('/token', [McpOAuthController::class, 'token']);
    Route::post('/register', [McpOAuthController::class, 'register']);
});

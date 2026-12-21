<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Banner;
use App\Models\Category;
use App\Models\Coupon;
use App\Models\DealOfTheDay;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\Product;
use App\Models\Review;
use App\Models\RobotsMetaContent;
use App\Models\Seller;
use App\Services\AppPromoService;
use App\Services\HomePageCacheService;
use App\Traits\CacheManagerTrait;
use App\Traits\EmailTemplateTrait;
use App\Traits\InHouseTrait;
use App\Utils\CategoryManager;
use App\Utils\Helpers;
use App\Utils\ProductManager;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Models\AuctionProduct;

class HomeController extends Controller
{
    use CacheManagerTrait;
    use EmailTemplateTrait, InHouseTrait;

    private const SHOP_PRODUCTS_PER_CATEGORY = 16;

    private const SHOP_INITIAL_VISIBLE_PRODUCTS = 16;

    private const SHOP_TICKER_PRODUCTS_LIMIT = 12;

    public function __construct(
        private readonly Product $product,
        private readonly Order $order,
        private readonly OrderDetail $orderDetails,
        private readonly Category $category,
        private readonly Seller $seller,
        private readonly Review $review,
        private readonly DealOfTheDay $dealOfTheDay,
        private readonly Banner $banner,
        private readonly AppPromoService $appPromoService,
        private readonly HomePageCacheService $homePageCacheService,
    ) {}

    public function index(): View|Response
    {
        $themeName = theme_root_path();

        return match ($themeName) {
            'default' => self::default_theme(),
            'theme_aster' => self::theme_aster(),
        };
    }

    public function default_theme(): View|Response
    {
        if ($this->homePageCacheService->canServeFromCache(request: request())) {
            return response($this->homePageCacheService->remember(
                request: request(),
                renderPage: fn (): string => $this->renderDefaultThemeHomePage()->render(),
            ));
        }

        return $this->renderDefaultThemeHomePage();
    }

    private function renderDefaultThemeHomePage(): View
    {
        $brands = $this->cachePriorityWiseBrandList();
        $homeCategories = $this->cacheHomeCategoriesList();
        $topRatedProducts = $this->cacheTopRatedProductList();
        $latestProductsList = $this->cacheHomePageLatestProductList()->take(8);
        $bestSellProduct = $this->cacheBestSellProductList();
        $recommendedProduct = $this->cacheHomePageRandomSingleProductItem();
        $bannerTypeMainBanner = $this->cacheBannerForTypeMainBanner();
        $bannerTypeMainSectionBanner = $this->cacheBannerTable(bannerType: 'Main Section Banner');
        $topVendorsList = ProductManager::getPriorityWiseTopVendorQuery($this->cacheHomePageTopVendorsList());
        $bannerTypeFooterBanner = $this->cacheBannerTable(bannerType: 'Footer Banner', dataLimit: 10);
        $clearanceSaleProducts = $this->cacheHomePageClearanceSaleProducts();

        $categories = CategoryManager::getCategoriesWithCountingAndPriorityWiseSorting(dataForm: 'home_page');
        $userId = Auth::guard('customer')->user() ? Auth::guard('customer')->id() : 0;
        $flashDeal = ProductManager::getPriorityWiseFlashDealsProductsQuery(userId: $userId, dataLimit: 'all');
        $current_date = date('Y-m-d H:i:s');

        $bestSellProduct = $bestSellProduct->count() == 0 ? $latestProductsList : $bestSellProduct;
        $topRatedProducts = $topRatedProducts->count() == 0 ? $bestSellProduct : $topRatedProducts;

        $featuredProductsList = ProductManager::getPriorityWiseFeaturedProductsQuery(query: $this->product->active()->with(['clearanceSale' => function ($query) {
            return $query->active();
        }]), dataLimit: 12);
        $newArrivalProducts = ProductManager::getPriorityWiseNewArrivalProductsQuery(query: $this->product->active()->with(['clearanceSale' => function ($query) {
            return $query->active();
        }]), dataLimit: 8);

        $customersPicksProducts = $featuredProductsList->count() > 0 ? $featuredProductsList : $bestSellProduct;

        $dealOfTheDay = DealOfTheDay::with(['product' => function ($query) {
            return $query->active()->with(['clearanceSale' => function ($query) {
                return $query->active();
            }]);
        }])
            ->join('products', 'products.id', '=', 'deal_of_the_days.product_id')
            ->select('deal_of_the_days.*', 'products.unit_price')
            ->where('products.status', 1)
            ->where('deal_of_the_days.status', 1)
            ->first();

        $robotsMetaContentData = RobotsMetaContent::where('page_name', 'default')->first();

        $auctionProducts = getWebConfig(name: 'auction_feature_status') ? $this->getHomePageAuctionProductsList() : null;
        if ($auctionProducts && auth('customer')->check()) {
            $auctionProducts->load(['myBid', 'myParticipation']);
        }

        $categoryWiseShopProducts = $this->getCategoryWiseShopProducts(categories: $categories, productsPerCategory: self::SHOP_PRODUCTS_PER_CATEGORY);
        $shopTabCategories = $categories->whereIn('id', $categoryWiseShopProducts->keys());
        $shopProducts = $categoryWiseShopProducts->flatten(1);
        $activeShopCategory = $shopTabCategories->first();
        $activeShopCategoryId = $activeShopCategory['id'] ?? null;
        $activeShopCategorySlug = $activeShopCategory['slug'] ?? null;
        $shopInitialVisibleProducts = self::SHOP_INITIAL_VISIBLE_PRODUCTS;
        $tickerProducts = $shopProducts->unique('id')->take(self::SHOP_TICKER_PRODUCTS_LIMIT);
        $appPromoOffer = $this->appPromoService->getOffer();

        return view(VIEW_FILE_NAMES['home'],
            compact(
                'flashDeal', 'featuredProductsList', 'topRatedProducts', 'bestSellProduct', 'latestProductsList', 'categories', 'brands',
                'dealOfTheDay', 'topVendorsList', 'homeCategories', 'bannerTypeMainBanner', 'bannerTypeMainSectionBanner',
                'current_date', 'recommendedProduct', 'bannerTypeFooterBanner', 'newArrivalProducts', 'clearanceSaleProducts', 'robotsMetaContentData', 'auctionProducts',
                'shopProducts', 'shopTabCategories', 'activeShopCategoryId', 'activeShopCategorySlug', 'shopInitialVisibleProducts', 'tickerProducts', 'customersPicksProducts', 'appPromoOffer'
            )
        );
    }

    /**
     * Latest products of every home page category, keyed by category id, capped per category.
     * Products the category lists as an extra category are included; each product carries the tab it is shown under in listed_category_id.
     *
     * @return Collection<int, Collection<int, Product>>
     */
    private function getCategoryWiseShopProducts(Collection $categories, int $productsPerCategory): Collection
    {
        $extraProductsByCategory = $this->getActiveExtraCategoryProducts(categoryIds: $categories->pluck('id')->all());

        return $categories
            ->mapWithKeys(fn ($category) => [
                $category['id'] => $category->product
                    ->merge($extraProductsByCategory->get($category['id'], []))
                    ->sortByDesc('id')
                    ->take($productsPerCategory)
                    ->map(fn (Product $product) => (clone $product)->setAttribute('listed_category_id', $category['id']))
                    ->values(),
            ])
            ->filter(fn (Collection $products) => $products->isNotEmpty());
    }

    /**
     * Active products listed under the given categories as an extra category, keyed by category id.
     *
     * @param  array<int, int>  $categoryIds
     * @return Collection<int, array<int, Product>>
     */
    private function getActiveExtraCategoryProducts(array $categoryIds): Collection
    {
        $products = Product::active()
            ->with(['extraCategories:id', 'clearanceSale' => fn ($query) => $query->active()])
            ->withCount(['orderDetails'])
            ->whereHas('extraCategories', fn ($query) => $query->whereIn('categories.id', $categoryIds))
            ->get();

        $productsByCategory = collect();
        foreach ($products as $product) {
            foreach ($product->extraCategories as $extraCategory) {
                $productsByCategory->put($extraCategory->id, [...$productsByCategory->get($extraCategory->id, []), $product]);
            }
        }

        return $productsByCategory;
    }

    public function theme_aster(): View
    {
        $moreVendors = $this->cacheHomePageMoreVendorsList();
        $homeCategories = $this->cacheHomeCategoriesList();
        $latestProductsList = $this->cacheHomePageLatestProductList();
        $randomSingleProduct = $this->cacheHomePageRandomSingleProductItem();
        $topVendorsList = ProductManager::getPriorityWiseTopVendorQuery(query: $this->cacheHomePageTopVendorsList());
        $clearanceSaleProducts = $this->cacheHomePageClearanceSaleProducts();

        $categories = CategoryManager::getCategoriesWithCountingAndPriorityWiseSorting(dataLimit: 11);
        $userId = Auth::guard('customer')->user() ? Auth::guard('customer')->id() : 0;
        $flashDeal = ProductManager::getPriorityWiseFlashDealsProductsQuery(userId: $userId);
        $current_date = date('Y-m-d H:i:s');

        $findWhatYouNeedCategoriesData = Cache::remember(FIND_WHAT_YOU_NEED_CATEGORIES_LIST, CACHE_FOR_3_HOURS, function () {
            return $this->category->where('parent_id', 0)
                ->with(['childes' => function ($query) {
                    $query->with(['subCategoryProduct' => function ($query) {
                        return $query->active();
                    }]);
                }])
                ->with(['product' => function ($query) {
                    return $query->active()->withCount(['orderDetails']);
                }])
                ->get();
        });

        $findWhatYouNeedCategoriesData = CategoryManager::getPriorityWiseCategorySortQuery(query: $findWhatYouNeedCategoriesData);

        $findWhatYouNeedCategoriesData->map(function ($category) {
            $category->product_count = $category->product->count();
            unset($category->product);
            $category->childes?->map(function ($sub_category) {
                $sub_category->subCategoryProduct_count = $sub_category->subCategoryProduct->count();
                unset($sub_category->subCategoryProduct);
            });

            return $category;
        });
        $findWhatYouNeedCategories = $findWhatYouNeedCategoriesData->toArray();

        $getCategories = [];
        foreach ($findWhatYouNeedCategories as $category) {
            $slice = array_slice($category['childes'], 0, 4);
            $category['childes'] = $slice;
            $getCategories[] = $category;
        }

        $final_category = [];
        foreach ($getCategories as $category) {
            if (count($category['childes']) > 0) {
                $final_category[] = $category;
            }
        }
        $category_slider = array_chunk($final_category, 4);

        $featuredProductsList = $this->product->active()->with(['seller.shop', 'shop', 'flashDealProducts.flashDeal', 'clearanceSale' => function ($query) {
            return $query->active();
        }])
            ->where('featured', 1)
            ->withCount(['orderDetails']);
        $featuredProductsList = ProductManager::getPriorityWiseFeaturedProductsQuery(query: $featuredProductsList, dataLimit: 10);

        $featuredProductsList?->map(function ($product) use ($current_date) {
            $flashDealStatus = 0;
            $flash_deal_end_date = 0;
            if (count($product->flashDealProducts) > 0) {
                $flash_deal = $product->flashDealProducts[0]->flashDeal;
                if ($flash_deal) {
                    $start_date = date('Y-m-d H:i:s', strtotime($flash_deal->start_date));
                    $end_date = date('Y-m-d H:i:s', strtotime($flash_deal->end_date));
                    $flashDealStatus = $flash_deal->status == 1 && (($current_date >= $start_date) && ($current_date <= $end_date)) ? 1 : 0;
                    $flash_deal_end_date = $flash_deal->end_date;
                }
            }
            $product['flash_deal_status'] = $flashDealStatus;
            $product['flash_deal_end_date'] = $flash_deal_end_date;

            return $product;
        });
        $bestSellProduct = Product::active()->with([
            'reviews', 'rating', 'seller.shop',
            'flashDealProducts.flashDeal',
        ])->withCount(['reviews']);

        $orderDetails = Cache::remember(CACHE_ORDER_DETAILS_TABLE, CACHE_FOR_3_HOURS, function () {
            return OrderDetail::with('product')
                ->select('product_id', DB::raw('COUNT(product_id) as count'))
                ->groupBy('product_id')
                ->get();
        });

        $getOrderedProductIds = [];
        foreach ($orderDetails as $detail) {
            $getOrderedProductIds[] = $detail['product_id'];
        }
        $bestSellProduct = ProductManager::getPriorityWiseBestSellingProductsQuery(query: $bestSellProduct->whereIn('id', $getOrderedProductIds), dataLimit: 10);

        $bestSellProduct?->map(function ($product) use ($current_date) {
            $flashDealStatus = 0;
            $flashDealEndDate = 0;
            if (isset($product->flashDealProducts) && count($product->flashDealProducts) > 0) {
                $flashDeal = $product->flashDealProducts[0]->flashDeal;
                if ($flashDeal) {
                    $startDate = date('Y-m-d H:i:s', strtotime($flashDeal->start_date));
                    $endDate = date('Y-m-d H:i:s', strtotime($flashDeal->end_date));
                    $flashDealStatus = $flashDeal->status == 1 && (($current_date >= $startDate) && ($current_date <= $endDate)) ? 1 : 0;
                    $flashDealEndDate = $flashDeal->end_date;
                }
            }
            $product['flash_deal_status'] = $flashDealStatus;
            $product['flash_deal_end_date'] = $flashDealEndDate;

            return $product;
        });

        $justForYouProducts = $this->cacheHomePageJustForYouProductList();
        if (auth('customer')->check()) {
            $orders = $this->order->where(['customer_id' => auth('customer')->id()])->with(['details'])->get();

            if ($orders) {
                $orders = $orders?->map(function ($order) {
                    $orderDetails = $order->details->map(function ($detail) {
                        $product = json_decode($detail?->product_details ?? '') ?? null;
                        $category = $product?->category_ids ? json_decode($product?->category_ids)[0]->id : null;
                        if ($category) {
                            $detail['category_id'] = $category;
                        }

                        return $detail;
                    });
                    try {
                        $order['id'] = $orderDetails[0]->id;
                        $order['category_id'] = $orderDetails[0]?->category_id ?? null;
                    } catch (\Throwable $th) {

                    }

                    return $order;
                });

                $orderCategories = [];
                foreach ($orders as $order) {
                    if ($order['category_id']) {
                        $orderCategories[] = $order['category_id'];
                    }
                }
                $ids = array_unique($orderCategories);

                $justForYouProducts = $this->product->active()->with(['reviews' => fn ($q) => $q->active()])
                    ->where(function ($query) use ($ids) {
                        foreach ($ids as $id) {
                            $query->orWhere('category_ids', 'like', "%{$id}%");
                        }
                    })->inRandomOrder()->take(8)->get()->each(function ($product) {
                        $product->reviews_count = $product->reviews->count();
                        $product->average_rating = $product->reviews->avg('rating');
                        $product->total_rating = $product->reviews->sum('rating');
                    });
            }
        }

        $topRatedProducts = $this->cacheTopRatedProductList();

        if ($bestSellProduct->count() == 0) {
            $bestSellProduct = $latestProductsList;
        }

        if ($topRatedProducts->count() == 0) {
            $topRatedProducts = $bestSellProduct;
        }
        $dealOfTheDay = $this->dealOfTheDay->with(['product' => function ($query) {
            return $query->active()->with(['clearanceSale' => function ($query) {
                return $query->active();
            }]);
        }])
            ->join('products', 'products.id', '=', 'deal_of_the_days.product_id')
            ->select('deal_of_the_days.*', 'products.unit_price')
            ->where('products.status', 1)
            ->where('deal_of_the_days.status', 1)
            ->first();
        $recommendedProduct = $this->cacheHomePageRandomSingleProductItem();

        $banners = $this->cacheBannerTable();
        $bannerTypeMainBanner = [];
        $bannerTypeFooterBanner = [];
        $bannerTypeSidebarBanner = [];
        $bannerTypeMainSectionBanner = [];
        $bannerTypeTopSideBanner = [];

        foreach ($banners as $banner) {
            $banner['photo_full_url'] = $banner->photo_full_url;
            if ($banner->banner_type == 'Main Banner') {
                $bannerTypeMainBanner[] = $banner;
            } elseif ($banner->banner_type == 'Footer Banner') {
                $bannerTypeFooterBanner[] = $banner->toArray();
            } elseif ($banner->banner_type == 'Sidebar Banner') {
                $bannerTypeSidebarBanner[] = $banner;
            } elseif ($banner->banner_type == 'Main Section Banner') {
                $bannerTypeMainSectionBanner[] = $banner;
            } elseif ($banner->banner_type == 'Top Side Banner') {
                $bannerTypeTopSideBanner[] = $banner;
            }
        }

        $bannerTypeSidebarBanner = $bannerTypeSidebarBanner ? $bannerTypeSidebarBanner[0] : [];
        $bannerTypeMainSectionBanner = $bannerTypeMainSectionBanner ? $bannerTypeMainSectionBanner[0] : [];
        $bannerTypeTopSideBanner = $bannerTypeTopSideBanner ? $bannerTypeTopSideBanner[0] : [];
        $bannerTypeFooterBanner = $bannerTypeFooterBanner ? array_slice($bannerTypeFooterBanner, 0, 2) : [];

        $decimal_point = getWebConfig(name: 'decimal_point_settings');
        $decimal_point_settings = ! empty($decimal_point) ? $decimal_point : 0;
        $user = Helpers::getCustomerInformation();

        $order_again = $user != 'offline' ?
            $this->order->with('details.product')->where(['order_status' => 'delivered', 'customer_id' => $user->id])->latest()->take(8)->get()
            : [];

        $random_coupon = Coupon::with('seller')
            ->where(['status' => 1])
            ->whereDate('start_date', '<=', date('Y-m-d'))
            ->whereDate('expire_date', '>=', date('Y-m-d'))
            ->inRandomOrder()->take(3)->get();

        $topVendorsListSectionShowingStatus = false;
        foreach ($topVendorsList as $vendorList) {
            if ($vendorList->products_count > 0) {
                $topVendorsListSectionShowingStatus = true;
                break;
            }
        }

        $robotsMetaContentData = RobotsMetaContent::where('page_name', 'default')->first();
        $auctionProducts = getWebConfig(name: 'auction_feature_status') ? $this->getHomePageAuctionProductsList() : null;
        if ($auctionProducts && auth('customer')->check()) {
            $auctionProducts->load(['myBid', 'myParticipation']);
        }

        return view(VIEW_FILE_NAMES['home'],
            compact(
                'flashDeal', 'topRatedProducts', 'bestSellProduct', 'latestProductsList', 'featuredProductsList', 'dealOfTheDay', 'topVendorsList',
                'homeCategories', 'bannerTypeMainBanner', 'bannerTypeFooterBanner', 'randomSingleProduct', 'decimal_point_settings', 'justForYouProducts', 'moreVendors',
                'final_category', 'category_slider', 'order_again', 'bannerTypeSidebarBanner', 'bannerTypeMainSectionBanner', 'random_coupon', 'bannerTypeTopSideBanner',
                'categories', 'topVendorsListSectionShowingStatus', 'clearanceSaleProducts', 'recommendedProduct', 'robotsMetaContentData', 'auctionProducts'
            )
        );
    }

    public function getHomePageAuctionProductsList()
    {
        if (! getCheckAddonPublishedStatus(moduleName: 'Auction')) {
            return null;
        }

        return Cache::remember(CACHE_HOME_PAGE_AUCTION_PRODUCTS_LIST, CACHE_FOR_3_HOURS, function () {
            return AuctionProduct::active()
                ->whereAuctionCurrentStatus([AuctionStatus::LIVE, AuctionStatus::UPCOMING])
                ->orderByDesc('id')
                ->take(8)
                ->get();
        });
    }
}

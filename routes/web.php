<?php

use App\Http\Controllers\AdminChatbotController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\ChatbotController;
use App\Http\Controllers\DepartmentController;
use App\Http\Controllers\MenuController;
use App\Http\Controllers\PostController;
use App\Http\Controllers\SettingController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

$postDetailHandler = function (string $slug) {
    $cleanSlug = trim(urldecode($slug));

    $post = \App\Models\Post::query()
        ->where('slug', $cleanSlug)
        ->with(['category', 'seller', 'tests.questions'])
        ->first();


    abort_unless($post, 404);

    $relatedCourses = \App\Models\Post::query()
        ->whereIn('type', [\App\Models\Post::TYPE_COURSE, \App\Models\Post::TYPE_PRODUCT])
        ->where('is_active', true)
        ->when($post->id, function ($query) use ($post) {
            $query->where('id', '!=', $post->id);
        })
        ->when($post->category_id, function ($query) use ($post) {
            $query->where('category_id', $post->category_id);
        })
        ->latest('published_at')
        ->take(4)
        ->get();

    return view('frontend.course-details', compact('post', 'relatedCourses'));
};

$courseLearnHandler = function (string $slug) {
    if (!auth()->check()) {
        return redirect()->guest(route('frontend.login'))->with('info', 'Vui lòng đăng nhập để vào bài học.');
    }

    $cleanSlug = trim(urldecode($slug));

    $post = \App\Models\Post::query()
        ->where('slug', $cleanSlug)
        ->with(['category', 'seller'])
        ->first();

    abort_unless($post, 404);

    $userId = auth()->id();
    $userHistory = \App\Models\UserCourseHistory::firstOrCreate(
        ['user_id' => $userId, 'post_id' => $post->id],
        [
            'last_learned_at' => now(),
            'study_time_seconds' => 0,
            'current_page' => 1,
            'total_pages' => 0,
            'progress_percent' => 0,
        ]
    );
    $userHistory->update(['last_learned_at' => now()]);

    $cacheKey = "user_{$userId}_learned_post_{$post->id}";
    if (!cache()->has($cacheKey)) {
        $post->increment('view_count');
        cache()->put($cacheKey, true, now()->addYears(10));
    }

    // Lấy bài test riêng của khóa học hiện tại (post_id = $post->id)
    $courseTests = \App\Models\Test::where('post_id', $post->id)
        ->withCount('questions')
        ->latest()
        ->get();

    // Lấy các bài test chung (post_id is null hoặc 0, hoặc bài test không thuộc khóa này)
    $generalTests = \App\Models\Test::where(function ($q) use ($post) {
            $q->whereNull('post_id')
              ->orWhere('post_id', 0)
              ->orWhere('post_id', '!=', $post->id);
        })
        ->withCount('questions')
        ->latest()
        ->get();

    // Lấy kết quả làm bài của học viên
    $userTestResults = \App\Models\UserTestResult::where('user_id', $userId)
        ->get()
        ->groupBy('test_id')
        ->map(function ($items) {
            return [
                'attempts'   => $items->count(),
                'max_score'  => $items->max('score'),
                'is_passed'  => $items->contains('is_passed', true),
                'latest'     => $items->sortByDesc('created_at')->first(),
            ];
        });

    return view('frontend.course-learn', compact('post', 'userHistory', 'courseTests', 'generalTests', 'userTestResults'));
};

$fallbackCourseDetailHandler = function () {
    $post = \App\Models\Post::query()
        ->where('type', \App\Models\Post::TYPE_COURSE)
        ->where('is_active', true)
        ->with(['category', 'seller', 'tests.questions'])
        ->latest('published_at')
        ->first();

    abort_unless($post, 404);

    $relatedCourses = \App\Models\Post::query()
        ->where('type', \App\Models\Post::TYPE_COURSE)
        ->where('is_active', true)
        ->when($post->id, function ($query) use ($post) {
            $query->where('id', '!=', $post->id);
        })
        ->take(4)
        ->get();

    return view('frontend.course-details', compact('post', 'relatedCourses'));
};

Route::get('/', fn () => view('frontend.home'))->name('frontend.home');
Route::get('courses-v1.html', fn () => view('frontend.home'));
Route::get('courses-details-v2.html', $fallbackCourseDetailHandler)->name('frontend.courses.details.demo');
Route::get('courses/{slug}/hoc', fn (string $slug) => $courseLearnHandler($slug))->name('frontend.course.learn.prefix');
Route::get('hoc-khoa-hoc/{slug}', fn (string $slug) => $courseLearnHandler($slug))->name('frontend.course.learn');
Route::get('courses/{slug}/download-pdf', function (string $slug) {
    if (!auth()->check()) {
        return redirect()->guest(route('frontend.login'))->with('info', 'Vui lòng đăng nhập để tải tài liệu bài học.');
    }

    $post = \App\Models\Post::query()
        ->where('slug', $slug)
        ->firstOrFail();

    if (! $post->allow_download_pdf || empty($post->pdf_file)) {
        abort(403, 'Tài liệu khóa học này không cho phép tải về.');
    }

    $filePath = public_path(ltrim($post->pdf_file, '/'));
    if (! file_exists($filePath)) {
        abort(404, 'File tài liệu không tồn tại trên hệ thống.');
    }

    $extension = pathinfo($filePath, PATHINFO_EXTENSION);
    $downloadName = \Illuminate\Support\Str::slug($post->title) . '.' . ($extension ?: 'pdf');

    return response()->download($filePath, $downloadName);
})->name('frontend.course.download-pdf');
Route::get('courses/{slug}', fn (string $slug) => $postDetailHandler($slug))->name('frontend.courses.show');
Route::get('products/{slug}', fn (string $slug) => $postDetailHandler($slug))->name('frontend.products.show.legacy');
Route::get('news/{slug}', fn () => view('frontend.home'))->name('frontend.news.show.legacy');

Route::get('bai-kiem-tra', [\App\Http\Controllers\FrontendTestController::class, 'index'])->name('frontend.tests.index');
Route::get('bai-kiem-tra/ket-qua/{result_id}', [\App\Http\Controllers\FrontendTestController::class, 'viewResult'])->name('frontend.tests.result');
Route::get('bai-kiem-tra/{test_id}', [\App\Http\Controllers\FrontendTestController::class, 'show'])->name('frontend.tests.show');
Route::post('bai-kiem-tra/{test_id}/submit', [\App\Http\Controllers\TestController::class, 'submitTest'])->name('frontend.tests.submit');
Route::get('bao-cao-bai-thi', [\App\Http\Controllers\FrontendTestReportController::class, 'index'])->name('frontend.admin.reports.tests');
Route::get('bao-cao-bai-thi/lich-su-nhan-vien', [\App\Http\Controllers\FrontendTestReportController::class, 'userTestHistory'])->name('frontend.admin.reports.user-test-history');
Route::get('bao-cao-tien-do-hoc-tap', [\App\Http\Controllers\FrontendLearningReportController::class, 'index'])->name('frontend.admin.reports.learning');
Route::get('bao-cao-tien-do-hoc-tap/xuat-excel', [\App\Http\Controllers\FrontendLearningReportController::class, 'exportExcel'])->name('frontend.admin.reports.learning.export');

// Frontend Authentication Routes
Route::get('sso/callback', [\App\Http\Controllers\SsoClientController::class, 'callback'])->name('sso.callback');
Route::controller(AuthController::class)->group(function () {
    Route::get('login', function (\Illuminate\Http\Request $request) {
        if (auth()->check()) {
            return redirect('/');
        }
        if ($request->boolean('local')) {
            return app(AuthController::class)->showLoginForm();
        }
        return app(\App\Http\Controllers\SsoClientController::class)->redirectToPortal();
    })->name('frontend.login');
    Route::post('login', 'login')->name('frontend.login.post');
    Route::get('sign-in.html', fn() => redirect()->route('frontend.login'));
    Route::get('dang-nhap', fn() => redirect()->route('frontend.login'));

    Route::get('register', 'showRegisterForm')->name('frontend.register');
    Route::post('register', 'register')->name('frontend.register.post');
    Route::get('sign-up.html', 'showRegisterForm');
    Route::get('dang-ky', 'showRegisterForm');

    Route::post('logout', 'logout')->name('frontend.logout');
    Route::get('logout', 'logout')->name('frontend.logout.get');
    Route::post('forgot-password', 'forgotPassword')->name('frontend.forgot-password');
    Route::middleware('auth')->group(function () {
        Route::get('profile', 'showProfile')->name('frontend.profile');
        Route::post('profile', 'updateProfile')->name('frontend.profile.update');
        Route::get('lich-su-hoc-tap', 'learningHistory')->name('frontend.history.learning');
        Route::get('lich-su-lam-bai', 'testHistory')->name('frontend.history.tests');
    });
});

// Google Authentication Routes
Route::get('auth/google', [\App\Http\Controllers\GoogleAuthController::class, 'redirectToGoogle'])->name('auth.google');
Route::get('auth/google/callback', [\App\Http\Controllers\GoogleAuthController::class, 'handleGoogleCallback'])->name('auth.google.callback');
Route::post('profile/unlink-google', [\App\Http\Controllers\GoogleAuthController::class, 'unlinkGoogle'])->name('frontend.profile.unlink-google')->middleware('auth');

// AI Chatbot Widget API Route
Route::post('/api/chatbot/ask', [ChatbotController::class, 'ask'])->name('api.chatbot.ask');

// Learning Tracking Heartbeat API Route
Route::post('/api/courses/{slug}/track-learning', [\App\Http\Controllers\CourseLearningController::class, 'trackLearning'])->name('api.course.track-learning');


Route::prefix('admin')->name('backend.')->group(function () {
    Route::controller(AdminController::class)->name('admin.')->group(function () {
        Route::get('/', 'dashboard')->name('dashboard');
        Route::get('login', 'login')->name('login');
        Route::post('login', 'authenticate')->name('authenticate');
        Route::post('logout', 'logout')->name('logout');
        Route::post('uploads/editor-image', fn () => response()->json([
            'url' => asset('admin-assets/images/logo-sm.png'),
        ]))->name('uploads.editor-image');
    });

    $redirectToDashboard = fn () => redirect()->route('backend.admin.dashboard');

    Route::controller(PostController::class)->group(function () {
        Route::get('news', 'index')->name('news.index')->defaults('type', 'news');
        Route::get('news/create', 'create')->name('news.create')->defaults('type', 'news');
        Route::post('news', 'store')->name('news.store')->defaults('type', 'news');
        Route::get('news/{post}/edit', 'edit')->name('news.edit')->defaults('type', 'news');
        Route::put('news/{post}', 'update')->name('news.update')->defaults('type', 'news');
        Route::delete('news/{post}', 'destroy')->name('news.destroy')->defaults('type', 'news');
        Route::patch('news/{post}/toggle-status', 'toggleStatus')->name('news.toggle-status')->defaults('type', 'news');

        Route::get('courses', 'index')->name('courses.index')->defaults('type', 'course');
        Route::get('courses/create', 'create')->name('courses.create')->defaults('type', 'course');
        Route::post('courses', 'store')->name('courses.store')->defaults('type', 'course');
        Route::get('courses/{post}/edit', 'edit')->name('courses.edit')->defaults('type', 'course');
        Route::put('courses/{post}', 'update')->name('courses.update')->defaults('type', 'course');
        Route::delete('courses/{post}', 'destroy')->name('courses.destroy')->defaults('type', 'course');
        Route::patch('courses/{post}/toggle-status', 'toggleStatus')->name('courses.toggle-status')->defaults('type', 'course');
        Route::patch('courses/{post}/toggle-featured', 'toggleFeatured')->name('courses.toggle-featured')->defaults('type', 'course');
        Route::patch('courses/{post}/toggle-special', 'toggleSpecial')->name('courses.toggle-special')->defaults('type', 'course');

        Route::get('products', fn () => redirect()->route('backend.courses.index'))->name('products.index');
        Route::get('products/create', fn () => redirect()->route('backend.courses.create'))->name('products.create');
    });

    Route::controller(\App\Http\Controllers\AdminTestController::class)->group(function () {
        Route::get('tests', 'index')->name('tests.index');
        Route::get('tests/create', 'create')->name('tests.create');
        Route::get('tests/sample-excel', 'downloadSampleExcel')->name('tests.sample-excel');
        Route::get('tests/{test}', 'show')->name('tests.show');
        Route::get('tests/{test}/edit', 'edit')->name('tests.edit');
        Route::post('tests/import', 'import')->name('tests.import');
        Route::post('tests', 'import')->name('tests.store');
        Route::put('tests/{test}', 'update')->name('tests.update');
        Route::patch('tests/{test}/toggle-special', 'toggleSpecial')->name('tests.toggle-special');
        Route::delete('tests/{test}', 'destroy')->name('tests.destroy');
    });

    Route::controller(\App\Http\Controllers\FrontendLearningReportController::class)->group(function () {
        Route::get('reports/learning-progress', 'index')->name('reports.learning');
        Route::get('reports/learning-progress/export', 'exportExcel')->name('reports.learning.export');
    });


    Route::get('customer-inquiries', $redirectToDashboard)->name('customer-inquiries.index');
    Route::get('seo', $redirectToDashboard)->name('seo.edit');

    Route::controller(CategoryController::class)->group(function () {
        Route::get('categories', 'index')->name('categories.index');
        Route::get('categories/create', 'create')->name('categories.create');
        Route::post('categories', 'store')->name('categories.store');
        Route::get('categories/{category}/edit', 'edit')->name('categories.edit');
        Route::put('categories/{category}', 'update')->name('categories.update');
        Route::delete('categories/{category}', 'destroy')->name('categories.destroy');
        Route::patch('categories/{category}/toggle-status', 'toggleStatus')->name('categories.toggle-status');
        Route::patch('categories/{category}/sort-order', 'updateSortOrder')->name('categories.update-sort-order');
    });

    Route::controller(MenuController::class)->group(function () {
        Route::get('menus', 'index')->name('menus.index');
        Route::get('menus/create', 'create')->name('menus.create');
        Route::post('menus', 'store')->name('menus.store');
        Route::get('menus/{menu}/edit', 'edit')->name('menus.edit');
        Route::put('menus/{menu}', 'update')->name('menus.update');
        Route::delete('menus/{menu}', 'destroy')->name('menus.destroy');
        Route::patch('menus/{menu}/toggle-status', 'toggleStatus')->name('menus.toggle-status');
        Route::patch('menus/{menu}/sort-order', 'updateSortOrder')->name('menus.update-sort-order');
    });

    Route::controller(SettingController::class)->group(function () {
        Route::get('settings', 'edit')->name('settings.edit');
        Route::put('settings', 'update')->name('settings.update');
    });

    Route::controller(\App\Http\Controllers\AdminGoogleAuthController::class)->group(function () {
        Route::get('google-auth', 'index')->name('google-auth.index');
        Route::post('google-auth', 'update')->name('google-auth.update');
        Route::match(['get', 'post'], 'google-auth/fix-db', 'fixDatabase')->name('google-auth.fix-db');
    });

    Route::controller(AdminChatbotController::class)->group(function () {
        Route::get('chatbot', 'edit')->name('chatbot.edit');
        Route::put('chatbot', 'update')->name('chatbot.update');
    });

    Route::controller(DepartmentController::class)->group(function () {
        Route::get('departments', 'index')->name('departments.index');
        Route::get('departments/create', 'create')->name('departments.create');
        Route::post('departments', 'store')->name('departments.store');
        Route::get('departments/{department}/edit', 'edit')->name('departments.edit');
        Route::put('departments/{department}', 'update')->name('departments.update');
        Route::delete('departments/{department}', 'destroy')->name('departments.destroy');
        Route::patch('departments/{department}/toggle-status', 'toggleStatus')->name('departments.toggle-status');
        Route::patch('departments/{department}/sort-order', 'updateSortOrder')->name('departments.update-sort-order');
    });

    Route::controller(\App\Http\Controllers\EmployeeController::class)->group(function () {
        Route::get('employees', 'index')->name('employees.index');
    });

    Route::controller(UserController::class)->group(function () {
        Route::get('users', 'index')->name('users.index');
        Route::get('users/create', 'create')->name('users.create');
        Route::post('users', 'store')->name('users.store');
        Route::post('users/quick-add', 'quickAdd')->name('users.quick-add');
        Route::post('users/bulk-department', 'bulkUpdateDepartment')->name('users.bulk-department');
        Route::get('users/sample-excel', 'downloadSampleExcel')->name('users.sample-excel');
        Route::post('users/import-excel', 'importExcel')->name('users.import-excel');
        Route::get('users/{user}/edit', 'edit')->name('users.edit');
        Route::put('users/{user}', 'update')->name('users.update');
        Route::delete('users/{user}', 'destroy')->name('users.destroy');
        Route::patch('users/{user}/toggle-status', 'toggleStatus')->name('users.toggle-status');
    });

    Route::controller(\App\Http\Controllers\Backend\TopicController::class)->group(function () {
        Route::get('topics', 'index')->name('topics.index');
        Route::get('topics/create', 'create')->name('topics.create');
        Route::post('topics', 'store')->name('topics.store');
        Route::get('topics/{topic}/edit', 'edit')->name('topics.edit');
        Route::put('topics/{topic}', 'update')->name('topics.update');
        Route::delete('topics/{topic}', 'destroy')->name('topics.destroy');
        Route::post('topics/quick-add', 'quickAdd')->name('topics.quick-add');
    });

    Route::controller(\App\Http\Controllers\SliderController::class)->group(function () {
        Route::get('sliders', 'index')->name('sliders.index');
        Route::get('sliders/create', 'create')->name('sliders.create');
        Route::post('sliders', 'store')->name('sliders.store');
        Route::get('sliders/{slider}/edit', 'edit')->name('sliders.edit');
        Route::put('sliders/{slider}', 'update')->name('sliders.update');
        Route::delete('sliders/{slider}', 'destroy')->name('sliders.destroy');
    });
    Route::controller(\App\Http\Controllers\HomepageCategoryController::class)->group(function () {
        Route::get('homepage-categories', 'index')->name('homepage_categories.index');
        Route::get('homepage-categories/create', 'create')->name('homepage_categories.create');
        Route::post('homepage-categories', 'store')->name('homepage_categories.store');
        Route::get('homepage-categories/{homepageCategory}/edit', 'edit')->name('homepage_categories.edit');
        Route::put('homepage-categories/{homepageCategory}', 'update')->name('homepage_categories.update');
        Route::delete('homepage-categories/{homepageCategory}', 'destroy')->name('homepage_categories.destroy');
    });

    Route::controller(\App\Http\Controllers\SharedDbConfigController::class)->group(function () {
        Route::get('shared-db-configs', 'index')->name('shared-db-configs.index');
        Route::get('shared-db-configs/create', 'create')->name('shared-db-configs.create');
        Route::post('shared-db-configs', 'store')->name('shared-db-configs.store');
        Route::post('shared-db-configs/test-connection', 'testConnection')->name('shared-db-configs.test-connection');
        Route::get('shared-db-configs/{sharedDbConfig}/edit', 'edit')->name('shared-db-configs.edit');
        Route::put('shared-db-configs/{sharedDbConfig}', 'update')->name('shared-db-configs.update');
        Route::delete('shared-db-configs/{sharedDbConfig}', 'destroy')->name('shared-db-configs.destroy');
        Route::patch('shared-db-configs/{sharedDbConfig}/toggle-status', 'toggleStatus')->name('shared-db-configs.toggle-status');
    });
});

$categoryHandler = function (string $categorySlug) use ($postDetailHandler) {
    $category = \App\Models\Category::query()
        ->where('slug', $categorySlug)
        ->where('is_active', true)
        ->first();

    if (! $category) {
        $menu = \App\Models\Menu::query()
            ->where('slug', $categorySlug)
            ->where('is_active', true)
            ->first();
        if ($menu) {
            $category = \App\Models\Category::query()
                ->where('slug', $categorySlug)
                ->orWhere('name', 'LIKE', $menu->name)
                ->where('is_active', true)
                ->first();
            if (! $category) {
                $category = new \App\Models\Category([
                    'name' => $menu->name,
                    'slug' => $menu->slug,
                    'type' => \App\Models\Category::TYPE_COURSE,
                    'is_active' => true,
                ]);
            }
        }
    }

    if (! $category) {
        $post = \App\Models\Post::query()
            ->where('slug', $categorySlug)
            ->where('is_active', true)
            ->first();

        if ($post) {
            return $postDetailHandler($categorySlug);
        }

        $topic = \App\Models\Topic::where('slug', $categorySlug)->first();
        if ($topic) {
            $category = new \App\Models\Category([
                'name' => $topic->name,
                'slug' => $topic->slug,
                'seo_title' => $topic->seo_title,
                'seo_description' => $topic->seo_description,
            ]);
            $category->is_topic = true;
            $category->topic_id = $topic->id;
        } else {
            abort(404);
        }
    }

    $categoryIds = [$category->id ?? 0];
    if ($category->exists && !isset($category->is_topic)) {
        $childIds = \App\Models\Category::query()
            ->where('parent_id', $category->id)
            ->where('is_active', true)
            ->pluck('id')
            ->toArray();
        $categoryIds = array_merge($categoryIds, $childIds);
    }

    $courses = \App\Models\Post::query()
        ->where('type', \App\Models\Post::TYPE_COURSE)
        ->where('is_active', true)
        ->when(isset($category->topic_id), function ($query) use ($category) {
            $query->whereHas('topics', function($q) use ($category) {
                $q->where('topics.id', $category->topic_id);
            });
        }, function ($query) use ($category, $categoryIds) {
            $query->when($category->exists, function ($q) use ($categoryIds) {
                $q->whereIn('category_id', $categoryIds);
            });
        })
        ->with(['category', 'seller'])
        ->withCount('learningHistories')
        ->latest('published_at')
        ->latest('id')
        ->paginate(12);

    return view('frontend.category', compact('category', 'courses'));
};

Route::get('danhmuc/{categorySlug}', $categoryHandler)->name('frontend.category.show.prefix');
Route::get('danhmuc/{categorySlug}/{slug}/hoc', fn (string $categorySlug, string $slug) => $courseLearnHandler($slug))->name('frontend.course.learn.category.prefix');
Route::get('danhmuc/{categorySlug}/{slug}', fn (string $categorySlug, string $slug) => $postDetailHandler($slug))->name('frontend.category.content.show.prefix');
Route::get('category/{categorySlug}', $categoryHandler);
Route::get('category/{categorySlug}/{slug}/hoc', fn (string $categorySlug, string $slug) => $courseLearnHandler($slug));
Route::get('category/{categorySlug}/{slug}', fn (string $categorySlug, string $slug) => $postDetailHandler($slug));
Route::get('{categorySlug}', $categoryHandler)
    ->where('categorySlug', '(?!admin|api|assets|storage|vendor|login|logout|register|dang-nhap|dang-ky|sign-in\.html|sign-up\.html|password|email|courses-v1\.html|courses-details-v2\.html)[^/]+')
    ->name('frontend.category.show');

Route::get('{categorySlug}/{slug}/hoc', fn (string $categorySlug, string $slug) => $courseLearnHandler($slug))
    ->where('categorySlug', '(?!admin|api|assets|storage|vendor)[^/]+')
    ->name('frontend.course.learn.category');

Route::get('{categorySlug}/{slug}', fn (string $categorySlug, string $slug) => $postDetailHandler($slug))
    ->where('categorySlug', '(?!admin|api|assets|storage|vendor)[^/]+')
    ->name('frontend.content.show');


Route::get('/run-setup', function () {
    try {
        if (!\Illuminate\Support\Facades\Schema::hasTable('post_topic')) {
            \Illuminate\Support\Facades\DB::statement('CREATE TABLE post_topic (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, post_id BIGINT UNSIGNED NOT NULL, topic_id BIGINT UNSIGNED NOT NULL, created_at TIMESTAMP NULL, updated_at TIMESTAMP NULL, FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE, FOREIGN KEY (topic_id) REFERENCES topics(id) ON DELETE CASCADE)');
            return 'Table post_topic created successfully!';
        }
        return 'Table post_topic already exists!';
    } catch (\Exception $e) {
        return 'Error: ' . $e->getMessage();
    }
});

Route::get('/run-symlink', function () {
    \Illuminate\Support\Facades\Artisan::call('storage:link');
    return 'Storage link created successfully!';
});


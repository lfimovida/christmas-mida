<?php

namespace App\Http\Controllers;

use App\Models\News;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class NewsController extends Controller
{
    public function index()
    {
        $news = News::orderBy('created_at', 'desc')
            ->take(5)
            ->get();

            $news = $news->map(function ($item) {
                $item->category_id = rand(1, 3);
                $item->url = "https://www.facebook.com/groups/570707111381801/";
                return $item;
            });
        Log::info($news);

        return response()->json($news);
    }
}

<?php

namespace App\Http\Controllers\V1\User;

use App\Http\Controllers\Controller;
use App\Models\Knowledge;
use App\Models\User;
use App\Services\UserService;
use App\Utils\Helper;
use Illuminate\Http\Request;

class KnowledgeController extends Controller
{
    public function fetch(Request $request)
    {
        if ($request->input('id')) {
            $knowledge = Knowledge::where('id', $request->input('id'))
                ->where('show', 1)
                ->first();
            if (!$knowledge) abort(404, __('Article does not exist'));
            $knowledge = $knowledge->toArray();
            $user = User::find($request->user['id']);
            $userService = new UserService();
            if (!$userService->isAvailable($user)) {
                $this->formatAccessData($knowledge['body']);
            }
            $subscribeUrl = Helper::getSubscribeUrl($user['token']);
            $knowledge['body'] = str_replace('{{siteName}}', config('v2board.app_name', 'V2Board'), $knowledge['body']);
            $knowledge['body'] = str_replace('{{subscribeUrl}}', $subscribeUrl, $knowledge['body']);
            $knowledge['body'] = str_replace('{{urlEncodeSubscribeUrl}}', urlencode($subscribeUrl), $knowledge['body']);
            $knowledge['body'] = str_replace(
                '{{safeBase64SubscribeUrl}}',
                str_replace(
                    array('+', '/', '='),
                    array('-', '_', ''),
                    base64_encode($subscribeUrl)
                ),
                $knowledge['body']
            );
            $knowledge['body'] = str_replace('{{subscribeToken}}', $user['token'], $knowledge['body']);
            return response([
                'data' => $knowledge
            ]);
        }
        $builder = Knowledge::select(['id', 'category', 'title', 'updated_at'])
            ->where('language', $request->input('language'))
            ->where('show', 1)
            ->orderBy('sort', 'ASC');
        $keyword = $request->input('keyword');
        if ($keyword) {
            $builder = $builder->where(function ($query) use ($keyword) {
                $query->where('title', 'LIKE', "%{$keyword}%")
                    ->orWhere('body', 'LIKE', "%{$keyword}%");
            });
        }

        $knowledges = $builder->get()
            ->groupBy('category');
        return response([
            'data' => $knowledges
        ]);
    }

    public function getCategory(Request $request)
    {
        $articles = Knowledge::where('show', 1);
        if ($request->filled('language')) {
            $articles->where('language', $request->input('language'));
        }
        return response(['data' => $articles->distinct()->orderBy('category')->pluck('category')]);
    }

    private function formatAccessData(&$body)
    {
        // Scan once. An unmatched opening marker hides the remainder of the article.
        $parts = preg_split('/(<!--access (?:start|end)-->)/', $body, -1, PREG_SPLIT_DELIM_CAPTURE);
        $depth = 0;
        $body = '';
        foreach ($parts as $part) {
            if ($part === '<!--access start-->') {
                if ($depth++ === 0) {
                    $body .= '<div class="v2board-no-access">' . __('You must have a valid subscription to view content in this area') . '</div>';
                }
            } elseif ($part === '<!--access end-->') {
                $depth = max(0, $depth - 1);
            } elseif ($depth === 0) {
                $body .= $part;
            }
        }
    }
}

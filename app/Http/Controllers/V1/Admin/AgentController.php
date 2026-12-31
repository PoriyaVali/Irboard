<?php

namespace App\Http\Controllers\V1\Admin;

use App\Http\Controllers\Controller;
use App\Services\Agent\Agent;
use App\Services\Agent\LocalModel;
use Illuminate\Http\Request;

/** The agents that fetch songs and apps: their sources, and what they found. See Agent. */
class AgentController extends Controller
{
    private function ready(): void
    {
        if (!Agent::ready()) abort(503, 'جدول‌های ایجنت هنوز ساخته نشده‌اند؛ دستور به‌روزرسانی پنل را اجرا کنید');
    }

    private function json($data)
    {
        return response()->json(['data' => $data], 200, [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function kind(Request $request): string
    {
        return $request->input('kind') === Agent::APPS ? Agent::APPS : Agent::MUSIC;
    }

    public function fetch(Request $request)
    {
        $this->ready();
        return $this->json(Agent::forAdmin($this->kind($request)));
    }

    public function items(Request $request)
    {
        $this->ready();
        return $this->json(Agent::items($this->kind($request), $request->only(['state', 'source_id', 'page', 'size', 'q'])));
    }

    public function modelStatus()
    {
        $this->ready();
        return $this->json(LocalModel::status());
    }

    public function modelUpdate(Request $request)
    {
        $this->ready();
        $input = $request->validate([
            'action' => 'required|string|in:install,disable,remove',
            'model' => 'sometimes|string|in:auto,0.6B,1.7B,4B,8B',
        ]);
        return $this->json(LocalModel::request($input['action'], $input['model'] ?? 'auto'));
    }

    public function settings(Request $request)
    {
        $this->ready();
        Agent::saveSettings($request->only(['notify', 'ai', 'ai_learn', 'ai_min_score', 'reset_brain', 'kind']));
        return $this->json(true);
    }

    public function sourceSave(Request $request)
    {
        $this->ready();
        return $this->json(Agent::saveSource($request->only(['id', 'kind', 'name', 'address', 'wanted', 'enabled', 'auto', 'every', 'per_day', 'options'])));
    }

    public function sourceDrop(Request $request)
    {
        $this->ready();
        Agent::dropSource((int)$request->input('id'));
        return $this->json(true);
    }

    public function sourceRun(Request $request)
    {
        $this->ready();
        Agent::runSource((int)$request->input('id'));
        return $this->json(true);
    }

    /** What an address would give, before it is saved. */
    public function sourceTest(Request $request)
    {
        $this->ready();
        return $this->json(Agent::test($request->only(['kind', 'address', 'options'])));
    }

    public function itemAccept(Request $request)
    {
        $this->ready();
        return $this->json(Agent::accept((array)$request->input('ids', []), $request->only(['sections', 'name', 'description', 'version']) ?: null));
    }

    public function itemRefuse(Request $request)
    {
        $this->ready();
        return $this->json(Agent::refuse((array)$request->input('ids', [])));
    }

    public function itemAgain(Request $request)
    {
        $this->ready();
        return $this->json(Agent::again((array)$request->input('ids', []), $request->boolean('publish', false)));
    }
}

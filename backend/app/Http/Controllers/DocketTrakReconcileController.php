<?php

namespace App\Http\Controllers;

use App\Services\DocketTrak\DocketTrakReconciler;
use Illuminate\Http\Request;

/** Multi-file DocketTrak update of existing portal cases: preview the changes, then apply the ticked ones. */
class DocketTrakReconcileController extends Controller
{
    private function gate(Request $request): void
    {
        abort_unless(in_array($request->user()->role, ['super_admin', 'partner'], true), 403, 'Only a System Admin or Partner can update cases from DocketTrak.');
    }

    public function preview(Request $request, DocketTrakReconciler $reconciler)
    {
        $this->gate($request);
        $request->validate(['files' => 'required|array|min:1|max:8', 'files.*' => 'file|max:20480']);
        $files = [];
        foreach ($request->file('files') as $file) {
            $files[] = ['path' => $file->getRealPath(), 'name' => $file->getClientOriginalName()];
        }
        try {
            return response()->json($reconciler->preview($files, $request->user()));
        } catch (\PhpOffice\PhpSpreadsheet\Exception $e) {
            abort(422, 'A file could not be read. Use .xlsx, .xls or .csv exports from DocketTrak.');
        }
    }

    public function apply(Request $request, DocketTrakReconciler $reconciler)
    {
        $this->gate($request);
        $data = $request->validate(['token' => 'required|string|max:64', 'accepted' => 'required|array|min:1|max:2000', 'accepted.*' => 'integer']);

        return response()->json($reconciler->apply($data['token'], $data['accepted'], $request->user(), $request->ip(), $request->userAgent()));
    }
}

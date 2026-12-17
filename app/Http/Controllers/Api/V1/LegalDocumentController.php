<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\LegalDocument;
use App\Services\ApiResponseService as Api;
use App\Services\Reports\LegalPdf;
use Illuminate\Http\Request;

class LegalDocumentController extends Controller
{
    public function show(Request $request, string $type)
    {
        $doc = $this->find($type, $request->query('version'));

        return $doc ? Api::success($doc, 'Document fetched') : Api::notFound('Document not found');
    }

    public function pdf(Request $request, string $type)
    {
        if (! $doc = $this->find($type, $request->query('version'))) {
            return Api::notFound('Document not found');
        }
        return response(LegalPdf::render($doc->title, $doc->version, $doc->effective_date->format('j M Y'), $doc->summary ?? [], $doc->sections), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "inline; filename=\"DimbaCast-{$type}-{$doc->version}.pdf\"",
        ]);
    }

    /** Superadmin: publish a new version. Existing versions cannot be changed. */
    public function store(Request $request)
    {
        $data = $request->validate([
            'type' => ['required', 'in:terms,privacy'],
            'version' => ['required', 'string', 'max:20', \Illuminate\Validation\Rule::unique('legal_documents')->where('type', $request->input('type'))],
            'title' => ['required', 'string', 'max:120'],
            'effective_date' => ['required', 'date', 'after_or_equal:today'],
            'sections' => ['required', 'array', 'min:1'],
            'sections.*.id' => ['required', 'string'],
            'sections.*.title' => ['required', 'string'],
            'sections.*.html' => ['required', 'string'],
            'summary' => ['nullable', 'array'],
        ]);
        // The HTML is shown to every visitor: keep plain formatting tags and safe links only.
        $data['sections'] = array_map(function ($s) {
            $html = strip_tags($s['html'], '<p><ul><ol><li><strong><em><a><div><span><h3><br><table><thead><tbody><tr><th><td><button>');
            $s['html'] = preg_replace(['/\s(on\w+|style)\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '/(javascript|data):/i'], '', $html);

            return $s;
        }, $data['sections']);

        return Api::created(LegalDocument::create($data), 'New version published');
    }

    private function find(string $type, ?string $version): ?LegalDocument
    {
        return $version ? LegalDocument::where(compact('type', 'version'))->first() : LegalDocument::current($type);
    }
}

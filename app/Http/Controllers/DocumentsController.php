<?php

namespace App\Http\Controllers;

use App\Models\Document;
use Inertia\Inertia;
use Carbon\Carbon;


class DocumentsController extends Controller
{

    public function generateFakeDocuments()
    {
        $documents = collect([]);
        $document = new Document();
        $document->name = "Decreto Lei";
        $document->path = "Decreto Lei.pdf";
        $document->size = 540;
        $document->url = "";
        $document->created_at = Carbon::now();
        $document->updated_at = Carbon::now();
        $documents->push($document);

        $document = new Document();
        $document->name = "Exemplo de queixa ao Banco";
        $document->path = "Exemplo De Queixa Ao Banco.pdf";
        $document->size = 540;
        $document->url = "";
        $document->created_at = Carbon::now();
        $document->updated_at = Carbon::now();
        $documents->push($document);

        $document = new Document();
        $document->name = "Apoio à Venda";
        $document->path = "Apoio A Venda.pdf";
        $document->size = 540;
        $document->url = "";
        $document->created_at = Carbon::now();
        $document->updated_at = Carbon::now();
        $documents->push($document);

        $document = new Document();
        $document->path = "Comissoes/Ficha Pagamento Julho.pdf";
        $document->size = 540;
        $document->url = "";
        $document->created_at = Carbon::now();
        $document->updated_at = Carbon::now();
        $documents->push($document);

        $document = new Document();
        $document->name = "Plano de Comissões";
        $document->path = "Plano De Comissoes.pdf";
        $document->size = 540;
        $document->url = "";
        $document->created_at = Carbon::now();
        $document->updated_at = Carbon::now();
        $documents->push($document);

        $document = new Document();
        $document->name = "RGPDs";
        $document->path = "RGPDs.pdf";
        $document->size = 540;
        $document->url = "";
        $document->created_at = Carbon::now();
        $document->updated_at = Carbon::now();
        $documents->push($document);

        $document = new Document();
        $document->path = "Comissoes Recebidas/Ficha Pagamento Agosto.pdf";
        $document->size = 540;
        $document->url = "";
        $document->created_at = Carbon::now();
        $document->updated_at = Carbon::now();
        $documents->push($document);

        $document = new Document();
        $document->path = "Comissoes Recebidas/Ficha Pagamento Julho.pdf";
        $document->size = 540;
        $document->url = "";
        $document->created_at = Carbon::now();
        $document->updated_at = Carbon::now();
        $documents->push($document);
        return $documents;
    }

    public function __invoke()
    {
        return Inertia::render('Documents/DocumentsDisplay', ['documents' => $this->generateFakeDocuments()]);
    }
}

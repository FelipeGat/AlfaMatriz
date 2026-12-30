<?php

namespace App\Http\Controllers;

use App\Models\Fornecedor;
use App\Support\Documento;
use Illuminate\Http\Request;

class FornecedorController extends Controller
{
    public function __construct()
    {
        $this->bloquearVisaoDaMatriz();
    }

    public function index()
    {
        return redirect()->route('cadastros-auxiliares.index');
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'razao_social' => 'required|string|max:255',
            'nome_fantasia' => 'nullable|string|max:255',
            'cpf_cnpj' => 'nullable|string|max:18',
            'email' => 'nullable|email|max:255',
            'telefone' => 'nullable|string|max:30',
        ]);

        $data['cpf_cnpj'] = Documento::limparSeTiverLetras($data['cpf_cnpj'] ?? null);

        Fornecedor::create($data);

        return back()->with('status', 'Fornecedor cadastrado.');
    }

    public function destroy(Fornecedor $fornecedor)
    {
        $fornecedor->delete();

        return back()->with('status', 'Fornecedor removido.');
    }
}

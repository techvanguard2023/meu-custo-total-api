<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class ProfileController extends Controller
{
    /** Atualiza os dados cadastrais do usuário logado. */
    public function update(Request $request)
    {
        $user = $request->user();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', Rule::unique('users', 'email')->ignore($user->id)],
            'phone' => ['required', 'string', 'max:20'],
        ]);

        $user->update($data);

        return response()->json([
            'message' => 'Dados atualizados com sucesso!',
            'user' => $user->fresh()->load('company'),
        ]);
    }

    /** Foto de perfil: aparece no topo do app e no menu. Guardada quadrada-ish em WebP (até 400px). */
    public function uploadAvatar(Request $request)
    {
        $request->validate([
            'avatar' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ], [
            'avatar.required' => 'Escolha uma foto.',
            'avatar.image' => 'O arquivo precisa ser uma imagem.',
            'avatar.mimes' => 'Use uma foto JPG, PNG ou WebP.',
            'avatar.max' => 'A foto pode ter no máximo 5 MB.',
        ]);

        $user = $request->user();
        $old = $user->avatar_path;
        $path = app(\App\Services\ImageOptimizer::class)->store($request->file('avatar'), 'avatars', 'avatar');
        $user->forceFill(['avatar_path' => $path])->save();
        if ($old) {
            Storage::disk('public')->delete($old);
        }

        return response()->json([
            'message' => 'Foto atualizada!',
            'user' => $user->fresh()->load('company'),
        ]);
    }

    public function destroyAvatar(Request $request)
    {
        $user = $request->user();
        if ($user->avatar_path) {
            Storage::disk('public')->delete($user->avatar_path);
            $user->forceFill(['avatar_path' => null])->save();
        }

        return response()->json([
            'message' => 'Foto removida.',
            'user' => $user->fresh()->load('company'),
        ]);
    }

    /** Troca a senha exigindo a senha atual. */
    public function updatePassword(Request $request)
    {
        $data = $request->validate([
            'current_password' => ['required', 'current_password'],
            // Mesmas regras do cadastro e do convite (User::STRONG_PASSWORD)
            'password' => [...User::STRONG_PASSWORD, 'confirmed'],
        ], [
            'current_password.current_password' => 'A senha atual está incorreta.',
            'password.confirmed' => 'A confirmação da nova senha não confere.',
            ...User::STRONG_PASSWORD_MESSAGES,
        ]);

        $request->user()->update([
            'password' => Hash::make($data['password']),
        ]);

        return response()->json(['message' => 'Senha alterada com sucesso!']);
    }
}

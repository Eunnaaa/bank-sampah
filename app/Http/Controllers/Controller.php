<?php

namespace App\Http\Controllers;

abstract class Controller
{
    /**
     * Pola LIKE "mengandung" yang memperlakukan % dan _ dari input pengguna sebagai teks biasa.
     */
    protected function containsPattern(string $term): string
    {
        return '%'.addcslashes($term, '\\%_').'%';
    }
}

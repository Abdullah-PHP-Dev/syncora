<?php

namespace App\Http\Controllers\Front;

use App\Http\Controllers\Controller;
use App\Services\PackagePresentationService;

class HomeController extends Controller
{
    public function __invoke(PackagePresentationService $presentation)
    {
        return $this->render('front.pages.home_option_one', $presentation);
    }

    public function optionOne(PackagePresentationService $presentation)
    {
        return $this->render('front.pages.home_option_one', $presentation);
    }

    private function render(string $view, PackagePresentationService $presentation)
    {
        $yearly = request('billing') === 'yearly';

        return view($view, $presentation->catalog() + compact('presentation', 'yearly'));
    }
}

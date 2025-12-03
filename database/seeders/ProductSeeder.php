<?php

namespace Database\Seeders;

use App\Models\Product;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class ProductSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
   Product::create([
            'name' => 'Limited Edition Flash Sale Item',
            'price' => 99.99,
            'stock' => 100, // Limited stock for flash sale
        ]);

        Product::create([
            'name' => 'Premium Flash Sale Bundle',
            'price' => 199.99,
            'stock' => 50,
        ]);    }
}

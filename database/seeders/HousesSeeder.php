<?php

namespace Database\Seeders;

use App\Models\House;
use App\Models\HouseImage;
use App\Models\User;
use Illuminate\Database\Seeder;

class HousesSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // Get RealEstateManager users for agent assignment
        $agents = User::role('RealEstateManager')->get();
        $agent1 = $agents->first();
        $agent2 = $agents->skip(1)->first();

        $houses = [
            [
                'listing_type' => 'buy',
                'location' => 'Pt - Vila Real, Parada de Cunhos',
                'city' => 'Vila Real',
                'district' => 'Parada de Cunhos',
                'property_type' => 'Moradia T3',
                'price' => 240000,
                'bedrooms' => 3,
                'bathrooms' => 2,
                'area' => 108,
                'lot_size' => 220,
                'year_built' => 2012,
                'energy_rating' => 'B',
                'description' => 'Apresentamos uma excelente oportunidade em Parada de Cunhos!

Esta moradia T3, com 108 m² de área, é o equilíbrio perfeito entre conforto, funcionalidade e bom gosto. Com três quartos espaçosos e três casas de banho modernas, oferece o espaço ideal para toda a família desfrutar do dia a dia com comodidade e privacidade.

Inserida numa zona tranquila e de fácil acesso, esta casa combina a serenidade da vida fora do centro com a proximidade de todos os serviços essenciais.

E o melhor? O preço está em descida! Uma oportunidade rara para quem procura um lar acolhedor, moderno e com excelente relação qualidade/preço.

Não deixes escapar esta oportunidade — agora é o momento certo para comprar a tua nova casa em Parada de Cunhos!',
                'location_description' => 'Situada em Parada de Cunhos, no concelho de Vila Real, esta propriedade oferece um estilo de vida tranquilo e familiar, rodeado pela natureza e com vistas desimpedidas. A localização combina a típica tranquilidade de uma zona residencial com a comodidade de estar a poucos minutos do centro de Vila Real, onde se encontram serviços essenciais como escolas, supermercados e farmácias.

O acesso às principais vias de comunicação é facilitado, tornando esta área ideal para quem procura qualidade de vida num ambiente sereno, sem abdicar da praticidade do dia a dia.

Parada de Cunhos é uma freguesia em crescimento, cada vez mais procurada por famílias e jovens casais que valorizam a tranquilidade, o espaço ao ar livre e a proximidade à cidade. A paisagem envolvente e o ambiente acolhedor fazem deste local o sítio perfeito para uma vida calma com todas as comodidades por perto.',
                'is_highlighted' => false,
                'highlight_message' => null,
                'agent_id' => $agent1?->id,
                'agent_photo' => 'img/house/PAULO REIS.png',
                'agent_name' => 'Manuel Tão',
                'agent_rating' => 5.6,
                'agent_max_rating' => 6,
                'latitude' => 41.2953,
                'longitude' => -7.7453,
                'images' => ['img/house/house-2.png', 'img/house/house-3.png', 'img/house/house-4.png'],
            ],
            [
                'listing_type' => 'rent',
                'location' => 'Pt - Vila Real, Parada de Cunhos',
                'city' => 'Vila Real',
                'district' => 'Parada de Cunhos',
                'property_type' => 'Moradia T3',
                'price' => 280000,
                'bedrooms' => 3,
                'bathrooms' => 2,
                'area' => 120,
                'lot_size' => 180,
                'year_built' => 2010,
                'energy_rating' => 'C',
                'description' => 'Moradia T3 com descida de preço! Esta propriedade com 95 m² de área privada oferece uma excelente oportunidade para arrendamento. Com dois quartos espaçosos e uma casa de banho, é ideal para casais ou pequenas famílias.

A moradia apresenta boas condições e está inserida numa zona tranquila de Parada de Cunhos. Com fácil acesso e proximidade aos serviços essenciais, esta é uma oportunidade que não deve perder!',
                'location_description' => 'Localizada em Parada de Cunhos, esta propriedade beneficia de uma localização privilegiada, combinando tranquilidade com acesso facilitado ao centro de Vila Real.',
                'is_highlighted' => true,
                'highlight_message' => 'Descida de Preço',
                'agent_id' => $agent2?->id,
                'agent_photo' => 'img/house/Tiago todo.png',
                'agent_name' => 'Tiago Silva',
                'agent_rating' => 5.8,
                'agent_max_rating' => 6,
                'latitude' => 41.2960,
                'longitude' => -7.7460,
                'images' => ['img/house/house-3.png', 'img/house/house-2.png', 'img/house/house-4.png'],
            ],
            [
                'listing_type' => 'buy',
                'location' => 'Pt - Vila Real, Parada de Cunhos',
                'city' => 'Vila Real',
                'district' => 'Parada de Cunhos',
                'property_type' => 'Moradia T2',
                'price' => 195000,
                'bedrooms' => 2,
                'bathrooms' => 1,
                'area' => 95,
                'lot_size' => 200,
                'year_built' => 2018,
                'energy_rating' => 'A',
                'description' => 'Moradia T2 moderna e acolhedora, com 95 m² de área privada. Esta propriedade recente oferece acabamentos de qualidade e uma distribuição funcional, ideal para casais ou pequenas famílias.

Com dois quartos e uma casa de banho, a moradia apresenta excelente isolamento térmico e certificado energético classe A, garantindo conforto e poupança energética.',
                'location_description' => 'Situada numa zona tranquila de Parada de Cunhos, esta propriedade oferece fácil acesso ao centro de Vila Real e a todos os serviços essenciais.',
                'is_highlighted' => false,
                'highlight_message' => null,
                'agent_id' => $agent1?->id,
                'agent_photo' => 'img/house/BICHO.png',
                'agent_name' => 'Carlos Santos',
                'agent_rating' => 5.2,
                'agent_max_rating' => 6,
                'latitude' => 41.2945,
                'longitude' => -7.7445,
                'images' => ['img/house/house-4.png', 'img/house/house-2.png', 'img/house/house-3.png'],
            ],
            [
                'listing_type' => 'buy',
                'location' => 'Pt - Vila Real, Parada de Cunhos',
                'city' => 'Vila Real',
                'district' => 'Parada de Cunhos',
                'property_type' => 'Moradia T4',
                'price' => 320000,
                'bedrooms' => 4,
                'bathrooms' => 3,
                'area' => 150,
                'lot_size' => 300,
                'year_built' => 2014,
                'energy_rating' => 'B',
                'description' => 'Excelente moradia T4 com descida de preço! Com 150 m² de área privada e 300 m² de terreno, esta propriedade oferece espaço generoso para toda a família.

Com quatro quartos e três casas de banho, esta moradia apresenta uma distribuição harmoniosa e acabamentos de qualidade. Uma oportunidade rara para quem procura espaço e conforto.',
                'location_description' => 'Localizada em Parada de Cunhos, esta moradia beneficia de uma localização privilegiada, com fácil acesso e proximidade aos serviços essenciais.',
                'is_highlighted' => true,
                'highlight_message' => 'Descida de Preço',
                'agent_id' => $agent1?->id,
                'agent_photo' => 'img/house/PAULO REIS.png',
                'agent_name' => 'Paulo Reis',
                'agent_rating' => 5.4,
                'agent_max_rating' => 6,
                'latitude' => 41.2965,
                'longitude' => -7.7470,
                'images' => ['img/house/house-2.png', 'img/house/house-3.png', 'img/house/house-4.png'],
            ],
            [
                'listing_type' => 'buy',
                'location' => 'Pt - Porto, Cedofeita',
                'city' => 'Porto',
                'district' => 'Cedofeita',
                'property_type' => 'Apartamento T3',
                'price' => 420000,
                'bedrooms' => 3,
                'bathrooms' => 2,
                'area' => 105,
                'lot_size' => 120,
                'year_built' => 2019,
                'energy_rating' => 'A',
                'description' => 'Apartamento T3 moderno em Cedofeita, Porto. Com 105 m² de área, este apartamento oferece acabamentos de qualidade e uma excelente localização no coração da cidade.

Com três quartos e duas casas de banho, este apartamento é ideal para quem procura viver no centro do Porto com todo o conforto.',
                'location_description' => 'Cedofeita é uma das zonas mais procuradas do Porto, oferecendo proximidade a todos os serviços, transportes e comércio.',
                'is_highlighted' => false,
                'highlight_message' => null,
                'agent_id' => $agent2?->id,
                'agent_photo' => 'img/house/PAULO REIS.png',
                'agent_name' => 'Paulo Reis',
                'agent_rating' => 5.4,
                'agent_max_rating' => 6,
                'latitude' => 41.1500,
                'longitude' => -8.6250,
                'images' => ['img/house/house-2.png', 'img/house/house-3.png', 'img/house/house-4.png'],
            ],
            [
                'listing_type' => 'buy',
                'location' => 'Pt - Lisboa, Chiado',
                'city' => 'Lisboa',
                'district' => 'Chiado',
                'property_type' => 'Apartamento T3',
                'price' => 480000,
                'bedrooms' => 3,
                'bathrooms' => 2,
                'area' => 95,
                'lot_size' => 110,
                'year_built' => 2018,
                'energy_rating' => 'A',
                'description' => 'Apartamento T3 no coração do Chiado, Lisboa. Com 95 m² de área, este apartamento oferece uma localização excecional e acabamentos de qualidade.

Com três quartos e duas casas de banho, este apartamento é ideal para quem procura viver no centro histórico de Lisboa.',
                'location_description' => 'O Chiado é uma das zonas mais emblemáticas de Lisboa, oferecendo cultura, comércio e uma vida urbana vibrante.',
                'is_highlighted' => false,
                'highlight_message' => null,
                'agent_id' => $agent1?->id,
                'agent_photo' => 'img/house/Tiago todo.png',
                'agent_name' => 'Tiago Silva',
                'agent_rating' => 5.8,
                'agent_max_rating' => 6,
                'latitude' => 38.7100,
                'longitude' => -9.1400,
                'images' => ['img/house/house-3.png', 'img/house/house-4.png', 'img/house/house-2.png'],
            ],
        ];

        foreach ($houses as $houseData) {
            $images = $houseData['images'];
            unset($houseData['images']);

            $house = House::create($houseData);

            // Create images
            foreach ($images as $index => $imagePath) {
                HouseImage::create([
                    'house_id' => $house->id,
                    'image_path' => $imagePath,
                    'order' => $index,
                ]);
            }
        }
    }
}

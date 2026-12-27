<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Starter packs (connected template library T6): ready-made asset categories, and the routine maintenance that goes with them,
 * for common kinds of business. A pack only ever adds: a category whose code the business already has (in use or archived) is
 * left alone, and so is a plan with the same name on the same category. Every value is a starting point the business edits.
 *
 * Useful lives are typical working lives for planning, not tax write-off periods: the business's accountant sets the lives it reports.
 */
final class StarterPacks
{
    /** The InfoDot processes these packs serve (connected template library standard). */
    public const PROCESSES = ['keeping-a-fixed-asset-register', 'maintaining-equipment-and-vehicles', 'workplace-health-and-safety-basics'];

    /**
     * @return array<string, array{name: string, for: string, categories: list<array{code: string, name: string, asset_class: string, useful_life_months: int}>, plans: list<array{category: string, name: string, interval_days: int, notes: string}>}>
     */
    public static function all(): array
    {
        return [
            'office' => [
                'name' => 'Office',
                'for' => 'Desks, computers and the equipment of a working office.',
                'categories' => [
                    ['code' => 'FURN', 'name' => 'Office furniture', 'asset_class' => 'Furniture and fittings', 'useful_life_months' => 72],
                    ['code' => 'COMP', 'name' => 'Computers and laptops', 'asset_class' => 'Computer equipment', 'useful_life_months' => 36],
                    ['code' => 'PRNT', 'name' => 'Printers and copiers', 'asset_class' => 'Office equipment', 'useful_life_months' => 60],
                    ['code' => 'PHON', 'name' => 'Phones and tablets', 'asset_class' => 'Computer equipment', 'useful_life_months' => 24],
                    ['code' => 'AIRC', 'name' => 'Air conditioners', 'asset_class' => 'Plant and equipment', 'useful_life_months' => 120],
                    ['code' => 'FIRE', 'name' => 'Fire extinguishers', 'asset_class' => 'Safety equipment', 'useful_life_months' => 120],
                ],
                'plans' => [
                    ['category' => 'AIRC', 'name' => 'Clean the air conditioner filters', 'interval_days' => 90, 'notes' => 'Clean or replace the filters and check the drain for blockages.'],
                    ['category' => 'FIRE', 'name' => 'Fire extinguisher service', 'interval_days' => 365, 'notes' => 'Service by an accredited company. Check the pressure gauge and the seal monthly in between.'],
                    ['category' => 'COMP', 'name' => 'Computer updates and backup check', 'interval_days' => 90, 'notes' => 'Install updates, check the antivirus, and confirm the last backup can be restored.'],
                ],
            ],
            'shop' => [
                'name' => 'Shop',
                'for' => 'Tills, shelving, fridges and the floor of a retail shop.',
                'categories' => [
                    ['code' => 'TILL', 'name' => 'Tills and card machines', 'asset_class' => 'Computer equipment', 'useful_life_months' => 48],
                    ['code' => 'SHLF', 'name' => 'Shelving and display units', 'asset_class' => 'Furniture and fittings', 'useful_life_months' => 96],
                    ['code' => 'FRDG', 'name' => 'Fridges and freezers', 'asset_class' => 'Plant and equipment', 'useful_life_months' => 96],
                    ['code' => 'SECU', 'name' => 'Cameras and alarms', 'asset_class' => 'Security equipment', 'useful_life_months' => 60],
                    ['code' => 'SIGN', 'name' => 'Signage', 'asset_class' => 'Furniture and fittings', 'useful_life_months' => 60],
                    ['code' => 'FIRE', 'name' => 'Fire extinguishers', 'asset_class' => 'Safety equipment', 'useful_life_months' => 120],
                ],
                'plans' => [
                    ['category' => 'FRDG', 'name' => 'Clean the fridge coils and check the seals', 'interval_days' => 90, 'notes' => 'Vacuum the condenser coils, check the door seals and log the temperature.'],
                    ['category' => 'SECU', 'name' => 'Test the cameras and the alarm', 'interval_days' => 30, 'notes' => 'Check every camera records, the alarm sounds and the panic buttons reach the security company.'],
                    ['category' => 'FIRE', 'name' => 'Fire extinguisher service', 'interval_days' => 365, 'notes' => 'Service by an accredited company. Check the pressure gauge and the seal monthly in between.'],
                ],
            ],
            'kitchen' => [
                'name' => 'Kitchen and food service',
                'for' => 'Cooking equipment, cold rooms and extraction in a restaurant or takeaway.',
                'categories' => [
                    ['code' => 'COOK', 'name' => 'Stoves, ovens and fryers', 'asset_class' => 'Plant and equipment', 'useful_life_months' => 96],
                    ['code' => 'COLD', 'name' => 'Fridges, freezers and cold rooms', 'asset_class' => 'Plant and equipment', 'useful_life_months' => 96],
                    ['code' => 'EXTR', 'name' => 'Extraction hoods and fans', 'asset_class' => 'Plant and equipment', 'useful_life_months' => 120],
                    ['code' => 'SMAL', 'name' => 'Small kitchen appliances', 'asset_class' => 'Plant and equipment', 'useful_life_months' => 36],
                    ['code' => 'GASI', 'name' => 'Gas installation', 'asset_class' => 'Plant and equipment', 'useful_life_months' => 180],
                    ['code' => 'FIRE', 'name' => 'Fire extinguishers and blankets', 'asset_class' => 'Safety equipment', 'useful_life_months' => 120],
                ],
                'plans' => [
                    ['category' => 'EXTR', 'name' => 'Clean the extraction filters', 'interval_days' => 14, 'notes' => 'Degrease or swap the hood filters. Grease build-up is a fire risk.'],
                    ['category' => 'COLD', 'name' => 'Clean the coils and check the temperatures', 'interval_days' => 30, 'notes' => 'Clean the condenser coils, check the door seals and compare the temperature log.'],
                    ['category' => 'GASI', 'name' => 'Gas installation inspection', 'interval_days' => 365, 'notes' => 'Inspection by a registered gas practitioner, who issues the certificate.'],
                    ['category' => 'FIRE', 'name' => 'Fire extinguisher service', 'interval_days' => 365, 'notes' => 'Service by an accredited company. Check the pressure gauge and the seal monthly in between.'],
                ],
            ],
            'workshop' => [
                'name' => 'Workshop',
                'for' => 'Machines, power tools and compressors in a workshop or small factory.',
                'categories' => [
                    ['code' => 'MACH', 'name' => 'Machinery', 'asset_class' => 'Plant and equipment', 'useful_life_months' => 120],
                    ['code' => 'PTOO', 'name' => 'Power tools', 'asset_class' => 'Tools', 'useful_life_months' => 48],
                    ['code' => 'COMPR', 'name' => 'Compressors', 'asset_class' => 'Plant and equipment', 'useful_life_months' => 120],
                    ['code' => 'GENR', 'name' => 'Generators', 'asset_class' => 'Plant and equipment', 'useful_life_months' => 120],
                    ['code' => 'LIFT', 'name' => 'Lifting equipment', 'asset_class' => 'Plant and equipment', 'useful_life_months' => 120],
                    ['code' => 'PPE', 'name' => 'Safety equipment', 'asset_class' => 'Safety equipment', 'useful_life_months' => 36],
                ],
                'plans' => [
                    ['category' => 'MACH', 'name' => 'Machine service', 'interval_days' => 180, 'notes' => 'Service to the maker\'s schedule: lubrication, belts, guards and emergency stops.'],
                    ['category' => 'COMPR', 'name' => 'Drain the compressor and check the safety valve', 'interval_days' => 30, 'notes' => 'Drain the water from the tank and test the pressure relief valve.'],
                    ['category' => 'GENR', 'name' => 'Generator test run', 'interval_days' => 30, 'notes' => 'Run under load for 30 minutes. Check the oil, coolant and fuel level.'],
                    ['category' => 'LIFT', 'name' => 'Lifting equipment inspection', 'interval_days' => 365, 'notes' => 'Inspection by a competent person, who records the result.'],
                ],
            ],
            'vehicles' => [
                'name' => 'Vehicles',
                'for' => 'Cars, bakkies, trucks and trailers the business runs.',
                'categories' => [
                    ['code' => 'CARS', 'name' => 'Passenger cars', 'asset_class' => 'Motor vehicles', 'useful_life_months' => 60],
                    ['code' => 'BAKK', 'name' => 'Bakkies and vans', 'asset_class' => 'Motor vehicles', 'useful_life_months' => 60],
                    ['code' => 'TRCK', 'name' => 'Trucks', 'asset_class' => 'Motor vehicles', 'useful_life_months' => 96],
                    ['code' => 'TRLR', 'name' => 'Trailers', 'asset_class' => 'Motor vehicles', 'useful_life_months' => 120],
                ],
                'plans' => [
                    ['category' => 'CARS', 'name' => 'Vehicle service', 'interval_days' => 180, 'notes' => 'Service at the interval in the service book, whichever comes first: time or distance.'],
                    ['category' => 'BAKK', 'name' => 'Vehicle service', 'interval_days' => 180, 'notes' => 'Service at the interval in the service book, whichever comes first: time or distance.'],
                    ['category' => 'TRCK', 'name' => 'Truck service', 'interval_days' => 90, 'notes' => 'Service at the interval in the service book. Check the brakes, tyres and lights.'],
                    ['category' => 'TRLR', 'name' => 'Trailer check', 'interval_days' => 180, 'notes' => 'Check the tyres, bearings, lights and coupling.'],
                ],
            ],
        ];
    }

    /** @return array{name: string, for: string, categories: list<array<string, mixed>>, plans: list<array<string, mixed>>}|null */
    public static function find(string $key): ?array
    {
        return self::all()[$key] ?? null;
    }
}

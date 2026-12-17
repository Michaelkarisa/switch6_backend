<?php

namespace App\Models;

use Illuminate\Support\Facades\Storage;

/** What an advertiser told us they will advertise, plus licensing and league-sponsor vetting state. */
class AdvertiserProfile extends BaseUuidModel
{
    protected $table = 'advertiser_profiles';

    /** Categories an advertiser can declare. Ads must stay within the declared category. */
    public const CATEGORIES = [
        // Betting, gaming and lotteries
        'betting' => 'Betting & sports betting',
        'casinos' => 'Casinos & gambling',
        'lotteries' => 'Lotteries & prize competitions',
        'gaming' => 'Gaming & entertainment platforms',
        // Alcohol and tobacco
        'alcohol' => 'Alcoholic beverages & breweries',
        'tobacco' => 'Tobacco & nicotine products',
        // Telecommunications and technology
        'telecom' => 'Telecommunications & mobile networks',
        'internet' => 'Internet service providers & broadband',
        'mobile_money' => 'Mobile money & payment services',
        'technology' => 'Technology & IT services',
        'software' => 'Software, SaaS & applications',
        'electronics' => 'Consumer electronics & gadgets',
        'cybersecurity' => 'Cybersecurity & digital security',
        'ai_technology' => 'Artificial intelligence & automation',
        'data_services' => 'Cloud computing, hosting & data centres',
        // Banking and financial services
        'banking' => 'Commercial & investment banking',
        'sacco' => 'SACCOs & cooperative societies',
        'microfinance' => 'Microfinance institutions',
        'insurance' => 'Insurance & reinsurance',
        'fintech' => 'Fintech & digital lending',
        'investment' => 'Investment firms & asset management',
        'forex' => 'Forex, foreign exchange & remittance',
        'pensions' => 'Pension & retirement schemes',
        'capital_markets' => 'Capital markets & securities',
        // Retail, wholesale and e-commerce
        'retail' => 'Retail stores & supermarkets',
        'ecommerce' => 'E-commerce & online marketplaces',
        'wholesale' => 'Wholesale & distribution',
        'fashion' => 'Fashion, clothing & apparel',
        'footwear' => 'Footwear, bags & accessories',
        'beauty_products' => 'Beauty, cosmetics & personal care products',
        'furniture' => 'Furniture & home furnishings',
        'home_appliances' => 'Home appliances & household products',
        'jewellery' => 'Jewellery, watches & luxury goods',
        'books_stationery' => 'Books, stationery & educational supplies',
        'hardware' => 'Hardware, tools & building supplies',
        // Food, beverages and FMCG
        'fmcg' => 'Fast-moving consumer goods (FMCG)',
        'food' => 'Food products & food manufacturers',
        'beverages' => 'Non-alcoholic beverages & bottled water',
        'restaurants' => 'Restaurants, cafes & fast food',
        'food_delivery' => 'Food delivery & catering services',
        'dairy' => 'Dairy & milk products',
        'agro_processing' => 'Agricultural & food processing',
        // Agriculture, livestock and fisheries
        'agriculture' => 'Agriculture & crop farming',
        'horticulture' => 'Horticulture, floriculture & fresh produce',
        'tea_coffee' => 'Tea, coffee & cash crops',
        'livestock' => 'Livestock & animal farming',
        'poultry' => 'Poultry & poultry products',
        'fisheries' => 'Fishing, aquaculture & seafood',
        'agritech' => 'Agricultural technology & farm inputs',
        'agricultural_machinery' => 'Agricultural machinery & equipment',
        'veterinary' => 'Veterinary services & animal health',
        // Automotive and transport
        'automotive' => 'Automotive & motor vehicle sales',
        'car_rental' => 'Car hire, leasing & vehicle rental',
        'automotive_parts' => 'Vehicle spare parts & accessories',
        'automotive_services' => 'Vehicle repair, garages & servicing',
        'motorcycles' => 'Motorcycles, boda boda & mobility',
        'fuel' => 'Petroleum, fuel stations & lubricants',
        'electric_vehicles' => 'Electric vehicles & charging solutions',
        'logistics' => 'Logistics, freight & cargo',
        'transport' => 'Public transport & mobility services',
        'aviation' => 'Aviation & airlines',
        'shipping' => 'Shipping, maritime & port services',
        'courier' => 'Courier, postal & delivery services',
        // Real estate and construction
        'real_estate' => 'Real estate & property agencies',
        'property_development' => 'Property development & housing projects',
        'property_management' => 'Property management & facilities',
        'construction' => 'Construction & civil engineering',
        'architecture' => 'Architecture & interior design',
        'building_materials' => 'Building materials & construction products',
        'interior_design' => 'Interior design & home improvement',
        'plumbing_electrical' => 'Plumbing, electrical & installation services',
        'surveying' => 'Land surveying & valuation',
        // Energy, water and utilities
        'electricity' => 'Electricity & power distribution',
        'renewable_energy' => 'Solar, wind & renewable energy',
        'energy_equipment' => 'Energy equipment & solutions',
        'water' => 'Water supply & treatment',
        'sanitation' => 'Sanitation & sewerage services',
        'waste_management' => 'Waste management & recycling',
        'petroleum' => 'Oil, gas & energy exploration',
        // Manufacturing and industrial
        'manufacturing' => 'Manufacturing & industrial products',
        'textiles' => 'Textiles, fabrics & garments manufacturing',
        'pharmaceutical_manufacturing' => 'Pharmaceutical manufacturing',
        'chemicals' => 'Chemicals, paints & industrial materials',
        'plastics' => 'Plastics, rubber & packaging',
        'metals' => 'Metal fabrication & steel products',
        'paper_printing' => 'Paper, printing & publishing',
        'furniture_manufacturing' => 'Furniture manufacturing',
        'mining' => 'Mining, minerals & quarrying',
        // Education and training
        'education' => 'Schools & basic education',
        'universities' => 'Universities & higher education',
        'colleges' => 'Colleges & technical institutions',
        'vocational_training' => 'TVET & vocational training',
        'online_learning' => 'Online learning & e-learning',
        'professional_training' => 'Professional certification & training',
        'study_abroad' => 'Study abroad & international education',
        'tutoring' => 'Tutoring & private tuition',
        // Healthcare and pharmaceuticals
        'health' => 'Hospitals & healthcare facilities',
        'clinics' => 'Medical clinics & specialist practices',
        'pharmacies' => 'Pharmacies & pharmaceutical retail',
        'medical_equipment' => 'Medical equipment & supplies',
        'laboratories' => 'Medical laboratories & diagnostics',
        'dental' => 'Dental & orthodontic services',
        'optical' => 'Optical, eye care & eyewear',
        'wellness' => 'Wellness, fitness & preventive healthcare',
        'mental_health' => 'Mental health & counselling services',
        'health_insurance' => 'Medical insurance & healthcare plans',
        'medical_tourism' => 'Medical tourism & specialist treatment',
        // Hospitality, tourism and travel
        'hotels' => 'Hotels, resorts & accommodation',
        'tourism' => 'Tourism & travel experiences',
        'travel_agencies' => 'Travel agencies & tour operators',
        'safaris' => 'Safaris, wildlife & conservation tourism',
        'restaurants_hospitality' => 'Hospitality & dining experiences',
        'events' => 'Events, conferences & exhibitions',
        'holiday_rentals' => 'Holiday homes & short-stay rentals',
        // Media, advertising and entertainment
        'media' => 'Media houses & broadcasting',
        'television' => 'Television & video production',
        'radio' => 'Radio stations & audio broadcasting',
        'digital_media' => 'Digital media & online publications',
        'advertising' => 'Advertising, marketing & PR agencies',
        'influencers' => 'Influencers & content creators',
        'music' => 'Music, recording & entertainment',
        'film' => 'Film, cinema & movie production',
        'photography' => 'Photography & creative studios',
        'sports' => 'Sports clubs, teams & sporting events',
        'sports_equipment' => 'Sports equipment & apparel',
        'arts_culture' => 'Arts, culture & creative industries',
        // Professional and business services
        'legal' => 'Legal services & law firms',
        'accounting' => 'Accounting, auditing & taxation',
        'consulting' => 'Management & business consulting',
        'human_resources' => 'Human resources & recruitment',
        'security' => 'Private security & protection services',
        'cleaning' => 'Cleaning & maintenance services',
        'business_support' => 'Business support & outsourcing',
        'engineering' => 'Engineering & technical services',
        'research' => 'Research, testing & laboratories',
        'design' => 'Graphic design & creative services',
        'printing' => 'Printing, signage & branding',
        'insurance_brokers' => 'Insurance brokers & financial advisory',
        // Personal and lifestyle services
        'salons' => 'Beauty salons, barbers & hair care',
        'spas' => 'Spas, massage & personal wellness',
        'gyms' => 'Gyms, fitness & personal training',
        'laundry' => 'Laundry & dry cleaning',
        'home_services' => 'Home repair & domestic services',
        'weddings' => 'Weddings & event planning',
        'childcare' => 'Childcare & daycare services',
        'pet_services' => 'Pet care, grooming & pet products',
        'funeral' => 'Funeral services & memorial products',
        // Government and public institutions
        'government' => 'National government & ministries',
        'county_government' => 'County governments & departments',
        'state_corporations' => 'State corporations & public agencies',
        'public_utilities' => 'Public utilities & service providers',
        'public_campaigns' => 'Public awareness & civic campaigns',
        'diplomatic' => 'Embassies & diplomatic missions',
        // NGOs, development and social organizations
        'ngo' => 'NGOs & non-profit organizations',
        'charity' => 'Charities & philanthropic organizations',
        'development' => 'Development agencies & donor organizations',
        'humanitarian' => 'Humanitarian & relief organizations',
        'environment' => 'Environmental & conservation organizations',
        'community' => 'Community-based organizations',
        'religious' => 'Religious organizations & institutions',
        'foundations' => 'Foundations & social enterprises',
        // Politics and civic participation
        'political_parties' => 'Political parties & campaigns',
        'elections' => 'Election & civic participation campaigns',
        'advocacy' => 'Advocacy & public interest organizations',
        // Other and emerging sectors
        'startups' => 'Startups & entrepreneurship',
        'innovation' => 'Innovation & research ventures',
        'blockchain' => 'Blockchain & Web3 services',
        'space_technology' => 'Space & satellite technology',
        'other' => 'Other industries & businesses',
    ];

    /** Retired keys: still labelled for existing profiles, no longer selectable. */
    private const LEGACY_CATEGORIES = ['finance' => 'Banking, SACCO & insurance'];

    /** Categories that need a licence copy on file before any ad can run. */
    public const LICENSED_CATEGORIES = ['betting', 'casinos'];

    protected $fillable = [
        'user_id', 'business_name', 'category', 'advertising_summary', 'website',
        'license_number', 'license_path', 'license_verified_at', 'license_verified_by',
        'policy_accepted_at', 'league_sponsor_requested_at', 'league_sponsor_approved_at',
        'league_sponsor_approved_by',
        'vetting_status', 'vetted_at', 'vetted_by', 'vetting_notes', 'violation_reason', 'violation_at',
    ];

    protected $casts = [
        'license_verified_at'         => 'datetime',
        'policy_accepted_at'          => 'datetime',
        'league_sponsor_requested_at' => 'datetime',
        'league_sponsor_approved_at'  => 'datetime',
        'vetted_at'                   => 'datetime',
        'violation_at'                => 'datetime',
    ];

    protected $appends = ['category_label', 'license_url', 'requires_license', 'is_league_sponsor'];

    protected $hidden = ['license_path'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function getCategoryLabelAttribute(): string
    {
        return self::CATEGORIES[$this->category] ?? self::LEGACY_CATEGORIES[$this->category] ?? ucfirst((string) $this->category);
    }

    public function getRequiresLicenseAttribute(): bool
    {
        return in_array($this->category, self::LICENSED_CATEGORIES, true);
    }

    public function getIsLeagueSponsorAttribute(): bool
    {
        return $this->isApproved() && $this->league_sponsor_approved_at !== null;
    }

    public function getLicenseUrlAttribute(): ?string
    {
        return $this->license_path ? Storage::disk('public')->url($this->license_path) : null;
    }

    public function isApproved(): bool
    {
        return $this->vetting_status === 'approved';
    }

    /**
     * An advertiser may run ads only once an admin has vetted them as real (vetting_status = approved),
     * and, for licensed categories such as betting, has verified the licence too.
     */
    public function canAdvertise(): bool
    {
        return $this->isApproved() && (! $this->requires_license || $this->license_verified_at !== null);
    }

    /** Why this advertiser can't advertise right now, in words the advertiser can read. */
    public function blockedReason(): ?string
    {
        return match (true) {
            $this->vetting_status === 'suspended' => 'Your advertiser account was suspended for a policy violation.',
            $this->vetting_status === 'rejected'  => 'Your advertiser details could not be verified' . ($this->vetting_notes ? ": {$this->vetting_notes}" : '.'),
            $this->vetting_status !== 'approved'  => 'Your account is being reviewed. You can start advertising once an admin verifies your details.',
            $this->requires_license && $this->license_verified_at === null => 'Your licence is still being verified.',
            default => null,
        };
    }
}

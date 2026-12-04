-- FactScan AI - Global Multi-Source News & Knowledge Verification Migration
-- Run against database: factscanai
-- Expand world_facts anytime via Wikimedia / Wikidata dumps using batch INSERT IGNORE.

CREATE TABLE IF NOT EXISTS global_news_index (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(500) NOT NULL,
    summary TEXT NOT NULL,
    source_name VARCHAR(150) NOT NULL,
    source_tier ENUM('WIRE', 'FACTCHECK', 'MAINSTREAM') NOT NULL DEFAULT 'MAINSTREAM',
    region VARCHAR(40) NOT NULL DEFAULT 'GLOBAL',
    url VARCHAR(1000) NOT NULL,
    published_at DATETIME NULL,
    claim_hash CHAR(32) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_claim_hash (claim_hash),
    INDEX idx_source_tier (source_tier),
    INDEX idx_region (region),
    INDEX idx_published_at (published_at),
    FULLTEXT KEY ft_title_summary (title, summary)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS world_facts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    subject VARCHAR(255) NOT NULL,
    predicate VARCHAR(120) NOT NULL DEFAULT 'FACT',
    fact_text TEXT NOT NULL,
    category VARCHAR(80) NOT NULL DEFAULT 'GENERAL_KNOWLEDGE',
    source_url VARCHAR(500) NOT NULL DEFAULT 'https://www.wikidata.org',
    claim_hash CHAR(32) NOT NULL,
    is_verified TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_world_fact_hash (claim_hash),
    INDEX idx_wf_category (category),
    FULLTEXT KEY ft_world_fact (subject, fact_text)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seed core Geography, Sovereign Nations, Capitals, Science, Health, Institutions & Public Figure Facts
INSERT IGNORE INTO world_facts (subject, predicate, fact_text, category, source_url, claim_hash, is_verified) VALUES
('India', 'SOVEREIGN_COUNTRY', 'India is an independent sovereign federal republic in South Asia consisting of 28 states and 8 union territories, with New Delhi as its capital.', 'GEOGRAPHY', 'https://www.un.org/en/about-us/member-states', MD5('India:SOVEREIGN_COUNTRY'), 1),
('New Delhi', 'CAPITAL_OF', 'New Delhi is the capital city of India.', 'GEOGRAPHY', 'https://en.wikipedia.org/wiki/New_Delhi', MD5('New Delhi:CAPITAL_OF:India'), 1),
('Paris France', 'CAPITAL_OF', 'Paris is the capital and most populous city of France.', 'GEOGRAPHY', 'https://en.wikipedia.org/wiki/Paris', MD5('Paris:CAPITAL_OF:France'), 1),
('Berlin Germany', 'CAPITAL_OF', 'Berlin is the capital and largest city of Germany.', 'GEOGRAPHY', 'https://en.wikipedia.org/wiki/Berlin', MD5('Berlin:CAPITAL_OF:Germany'), 1),
('London United Kingdom', 'CAPITAL_OF', 'London is the capital and largest city of England and the United Kingdom.', 'GEOGRAPHY', 'https://en.wikipedia.org/wiki/London', MD5('London:CAPITAL_OF:UK'), 1),
('Tokyo Japan', 'CAPITAL_OF', 'Tokyo is the capital and most populous city of Japan.', 'GEOGRAPHY', 'https://en.wikipedia.org/wiki/Tokyo', MD5('Tokyo:CAPITAL_OF:Japan'), 1),
('Washington United States', 'CAPITAL_OF', 'Washington, D.C. is the capital city of the United States of America.', 'GEOGRAPHY', 'https://en.wikipedia.org/wiki/Washington,_D.C.', MD5('Washington:CAPITAL_OF:USA'), 1),
('Beijing China', 'CAPITAL_OF', 'Beijing is the capital city of the People\'s Republic of China.', 'GEOGRAPHY', 'https://en.wikipedia.org/wiki/Beijing', MD5('Beijing:CAPITAL_OF:China'), 1),
('Ottawa Canada', 'CAPITAL_OF', 'Ottawa is the capital city of Canada.', 'GEOGRAPHY', 'https://en.wikipedia.org/wiki/Ottawa', MD5('Ottawa:CAPITAL_OF:Canada'), 1),
('Canberra Australia', 'CAPITAL_OF', 'Canberra is the capital city of Australia.', 'GEOGRAPHY', 'https://en.wikipedia.org/wiki/Canberra', MD5('Canberra:CAPITAL_OF:Australia'), 1),
('Africa Continent', 'CONTINENT', 'Africa is the world\'s second-largest and second-most populous continent, comprising 54 internationally recognized sovereign countries.', 'GEOGRAPHY', 'https://en.wikipedia.org/wiki/Africa', MD5('Africa:CONTINENT'), 1),
('Mount Everest', 'HIGHEST_MOUNTAIN', 'Mount Everest is Earth\'s highest mountain above sea level, located in the Himalayas on the border of Nepal and China, at 8,848.86 meters.', 'GEOGRAPHY', 'https://en.wikipedia.org/wiki/Mount_Everest', MD5('Mount Everest:HIGHEST_MOUNTAIN'), 1),
('Pacific Ocean', 'LARGEST_OCEAN', 'The Pacific Ocean is the largest and deepest of Earth\'s five oceanic divisions.', 'GEOGRAPHY', 'https://en.wikipedia.org/wiki/Pacific_Ocean', MD5('Pacific Ocean:LARGEST_OCEAN'), 1),
('Nile River', 'LONGEST_RIVER', 'The Nile is a major north-flowing river in northeastern Africa and is among the longest rivers in the world at roughly 6,650 km.', 'GEOGRAPHY', 'https://en.wikipedia.org/wiki/Nile', MD5('Nile:LONGEST_RIVER'), 1),
('Earth Shape Orbit', 'PLANETARY_SCIENCE', 'Earth is an oblate spheroid (round planet) that orbits the Sun every 365.25 days and rotates eastward causing the Sun to rise in the east.', 'SCIENCE', 'https://science.nasa.gov/earth/', MD5('Earth:PLANETARY_SCIENCE'), 1),
('Sun East Rise', 'ASTRONOMY', 'Because Earth rotates eastward on its axis, the Sun always rises in the east and sets in the west.', 'SCIENCE', 'https://science.nasa.gov', MD5('Sun:EAST_RISE'), 1),
('Moon Earth Satellite', 'ASTRONOMY', 'The Moon is Earth\'s only natural satellite and orbits Earth at an average distance of 384,400 kilometers.', 'SCIENCE', 'https://science.nasa.gov/moon/', MD5('Moon:EARTH_SATELLITE'), 1),
('Apollo 11 Moon Landing', 'SPACE_HISTORY', 'Apollo 11 landed the first humans on the Moon in July 1969 (Neil Armstrong and Buzz Aldrin) under NASA.', 'SCIENCE', 'https://www.nasa.gov/mission/apollo-11/', MD5('Apollo 11:MOON_LANDING'), 1),
('Water Boiling Point', 'PHYSICS_CONSTANT', 'Pure water boils at 100 degrees Celsius (212 degrees Fahrenheit) and freezes at 0 degrees Celsius at standard atmospheric pressure (1 atm).', 'SCIENCE', 'https://en.wikipedia.org/wiki/Properties_of_water', MD5('Water:BOILING_POINT'), 1),
('Water Chemical Formula H2O', 'CHEMISTRY', 'Water is a chemical compound with the chemical formula H2O, composed of two hydrogen atoms and one oxygen atom.', 'SCIENCE', 'https://en.wikipedia.org/wiki/Water', MD5('Water:FORMULA_H2O'), 1),
('Speed of Light', 'PHYSICS_CONSTANT', 'The speed of light in vacuum is exactly 299,792,458 meters per second (approximately 300,000 km/s).', 'SCIENCE', 'https://en.wikipedia.org/wiki/Speed_of_light', MD5('SpeedOfLight:CONSTANT'), 1),
('Human Anatomy Heart Bones', 'BIOLOGY', 'Adult humans normally have one four-chambered heart, 206 bones, and breathe oxygen (~21% of Earth\'s atmosphere, with ~78% nitrogen).', 'HEALTH', 'https://www.who.int', MD5('Human:ANATOMY_CORE'), 1),
('Photosynthesis Plants', 'BIOLOGY', 'Green plants convert sunlight, carbon dioxide, and water into glucose and oxygen through photosynthesis.', 'SCIENCE', 'https://en.wikipedia.org/wiki/Photosynthesis', MD5('Photosynthesis:BIOLOGY'), 1),
('DNA Genetic Material', 'BIOLOGY', 'Deoxyribonucleic acid (DNA) is the double-helix molecule that carries genetic instructions in living organisms.', 'SCIENCE', 'https://en.wikipedia.org/wiki/DNA', MD5('DNA:GENETIC_MATERIAL'), 1),
('Vaccines Immunity Safety', 'PUBLIC_HEALTH', 'Vaccines stimulate adaptive immunity against infectious diseases and are rigorously tested; reputable medical authorities (WHO, CDC) confirm vaccines do not cause autism and do not contain microchips.', 'HEALTH', 'https://www.who.int/news-room/questions-and-answers/item/vaccines-and-immunization-what-is-vaccination', MD5('Vaccines:WHO_SAFETY'), 1),
('Cancer Medical Evidence', 'PUBLIC_HEALTH', 'Evidence-based cancer treatments include surgery, chemotherapy, radiation, immunotherapy, and targeted therapy; no home beverage such as boiled lemon water or baking soda cures cancer.', 'HEALTH', 'https://www.who.int/health-topics/cancer', MD5('Cancer:EVIDENCE_TREATMENT'), 1),
('antibiotics Bacteria Not Viruses', 'PUBLIC_HEALTH', 'Antibiotics treat bacterial infections and are not effective against viral infections such as the common cold or influenza.', 'HEALTH', 'https://www.who.int/news-room/fact-sheets/detail/antibiotic-resistance', MD5('Antibiotics:BACTERIA_ONLY'), 1),
('World Health Organization WHO', 'UN_AGENCY', 'The World Health Organization (WHO) is a specialized agency of the United Nations responsible for international public health, headquartered in Geneva, Switzerland.', 'INSTITUTIONS', 'https://www.who.int/about', MD5('WHO:UN_AGENCY'), 1),
('United Nations UN', 'INTERNATIONAL_ORG', 'The United Nations (UN) is an intergovernmental organization founded in 1945 headquartered in New York City with 193 member states.', 'INSTITUTIONS', 'https://www.un.org/en/about-us', MD5('UN:ORG'), 1),
('ISRO India Space', 'SPACE_AGENCY', 'The Indian Space Research Organisation (ISRO) is India\'s national space agency, known for Chandrayaan-3 (first soft landing near the lunar south pole in 2023), Mangalyaan, and Aditya-L1.', 'SCIENCE', 'https://www.isro.gov.in', MD5('ISRO:INDIA_SPACE'), 1),
('NASA Space Agency', 'SPACE_AGENCY', 'NASA (National Aeronautics and Space Administration) is the independent U.S. government agency responsible for civilian space programs and aeronautics research.', 'SCIENCE', 'https://www.nasa.gov', MD5('NASA:SPACE_AGENCY'), 1),
('Reserve Bank of India RBI', 'CENTRAL_BANK', 'The Reserve Bank of India (RBI) is India\'s central bank and regulatory body overseeing the Indian banking system and rupee currency.', 'FINANCE', 'https://www.rbi.org.in', MD5('RBI:CENTRAL_BANK'), 1),
('Narendra Modi Prime Minister India', 'PUBLIC_FIGURE', 'Narendra Modi is an Indian politician who has served as the Prime Minister of India since May 2014.', 'PUBLIC_FIGURE', 'https://en.wikipedia.org/wiki/Narendra_Modi', MD5('NarendraModi:PM_INDIA'), 1),
('Droupadi Murmu President India', 'PUBLIC_FIGURE', 'Droupadi Murmu is an Indian politician serving as the 15th President of India since July 2022.', 'PUBLIC_FIGURE', 'https://en.wikipedia.org/wiki/Droupadi_Murmu', MD5('DroupadiMurmu:PRESIDENT_INDIA'), 1),
('Antonio Guterres UN Secretary General', 'PUBLIC_FIGURE', 'António Guterres is a Portuguese diplomat and politician serving as the Secretary-General of the United Nations since 2017.', 'PUBLIC_FIGURE', 'https://www.un.org/sg/en', MD5('AntonioGuterres:UN_SG'), 1),
('Paris Agreement Climate', 'INTERNATIONAL_TREATY', 'The Paris Agreement is a legally binding international treaty on climate change adopted in 2015 to limit global warming well below 2 degrees Celsius.', 'SCIENCE', 'https://unfccc.int/process-and-meetings/the-paris-agreement', MD5('ParisAgreement:CLIMATE'), 1),
('FIFA World Cup', 'SPORTS', 'The FIFA World Cup is the premier international men\'s association football tournament contested every four years; Argentina won the 2022 tournament in Qatar.', 'SPORTS', 'https://www.fifa.com', MD5('FIFA:WORLD_CUP'), 1),
('Olympic Games IOC', 'SPORTS', 'The Olympic Games are international multi-sport competitions governed by the International Olympic Committee (IOC), with Paris hosting the 2024 Summer Olympics.', 'SPORTS', 'https://olympics.com', MD5('Olympics:IOC'), 1);

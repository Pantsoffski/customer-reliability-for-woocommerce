# Rejestr kategorii zdarzeń CRW

## Kontrakt PHP v1

Zaufany kod WordPressa może podpiąć się pod akcję `custrefo_register_event_categories_v1`. CRW wywołuje ją przy pierwszym użyciu rejestru dla bieżącej witryny. Rejestracja przyjmuje dane prezentacji. Operacje na zdarzeniach nadal wymagają uprawnień operatora i dostępu do danego zamówienia.

Przed świeżą instalacją 1.0.2 zmień nasłuch akcji `crw_register_event_categories_v1` na nową nazwę. Rozszerzenie może zachować właściciela, kod i identyfikator znaczenia. Dezinstalacja wcześniejszego wydania usuwa przypisania CRW razem ze zdarzeniami. Nowy rejestr zapisuje przypisania od zera. [Przejście na 1.0.2](UPGRADING.md)

```php
use CustomerReliabilityForWooCommerce\EventCategories;

add_action( 'custrefo_register_event_categories_v1', static function (): void {
    EventCategories::register(
        'example-tools',
        'example-tools:handover',
        'handover_attempt_v1',
        array(
            'label'  => __( 'Handover issue', 'example-tools' ),
            'help'   => __( 'Record an issue during the final handover.', 'example-tools' ),
            'tone'   => 'amber',
            'icon'   => 'flag',
            'active' => true,
        )
    );
} );
```

- Przestrzeń nazw właściciela ma od 2 do 24 znaków. Lokalna część kodu ma od 1 do 39 znaków. Obie zaczynają się od małej litery ASCII i mogą zawierać małe litery, cyfry, podkreślenia lub łączniki. Dwukropek oddziela właściciela od lokalnej części. Łączna długość kodu wynosi maksymalnie 64 znaki.
- Trzeci argument jest trwałym identyfikatorem znaczenia. Ma od 1 do 64 znaków z tego samego alfabetu i zaczyna się od małej litery. Przydziel osobny kod, jeśli zmienia się znaczenie kategorii. Zmiana tłumaczenia, ikony lub koloru może zachować kod i identyfikator znaczenia.
- `label` przyjmuje do 100 znaków Unicode, a `help` do 350. Oba pola przyjmują zwykły tekst. Dozwolone kolory to `red`, `amber`, `blue` i `neutral`. Ikony wybiera się z `warning`, `phone`, `dismiss`, `flag` i `info`. `active` jest wartością logiczną.
- Rejestracja zwraca `false` dla błędnych danych, wywołania poza akcją, ponownej deklaracji w tym samym żądaniu oraz konfliktu właściciela lub znaczenia. Wbudowane identyfikatory mają zastrzeżony format bez przestrzeni nazw.
- Pierwsza rejestracja trwale przypisuje kod do właściciela i znaczenia w tabeli witryny. Przypisanie pozostaje po wyłączeniu rozszerzenia i po wygaśnięciu ostatniego zdarzenia. Właściciel odpowiada za utrzymanie znaczenia i przestrzeni nazw w kolejnych wydaniach.
- Kategorie z `active=false` pozostają czytelne i wypadają z wyboru dla nowych zdarzeń. Po wyłączeniu rozszerzenia zdarzenie otrzymuje neutralną etykietę „Niedostępna kategoria zdarzenia”. Nadal ma datę i opis. Uprawniony operator może edytować opis, przenieść zdarzenie do aktywnej kategorii albo je usunąć.

CRW przechowuje nazwę i opis kategorii na czas obsługi żądania. Dane zdarzenia zawierają kod kategorii, pierwotną datę i opcjonalny prywatny opis. Zdarzenie podlega zasadom eksportu, retencji, erasure i usuwania niezależnie od dostępności rozszerzenia. Odinstalowanie CRW usuwa rezerwacje kodów razem ze zdarzeniami. Rozszerzenie odpowiada za dane zapisywane we własnych zasobach.

# Jak agenci się uczą

Agent zaczyna każde zadanie z pustą pamięcią rozmowy. To, czego nauczył się wczoraj, istnieje
tylko wtedy, gdy ktoś to zapisał w miejscu, które agent jutro przeczyta. Ten dokument mówi,
co zapisywać, gdzie i kto to robi.

## Cztery miejsca na wiedzę

| Miejsce | Co tam trafia | Kto czyta |
|---|---|---|
| Reguły `.claude/rules/` | Pułapka w kodzie: „ten plik zmienia się tak, bo inaczej dzieje się to" | każdy, kto otwiera pasujący plik |
| Definicja agenta `.claude/agents/` | To, co dana rola musi wiedzieć zawsze, w każdym zadaniu | ten agent, przy każdym uruchomieniu |
| Pamięć agenta `.claude/agent-memory/<agent>/` | To, czego agent nauczył się sam podczas pracy | ten agent |
| [Zasady produktu](zasady-produktu.md) i dokumentacja obszaru | Decyzje właściciela i wiedza o tym, jak pracują wypożyczalnie | każdy agent zmieniający to, co widzi użytkownik |

## Skąd bierze się lekcja i dokąd idzie

| Sygnał | Dokąd |
|---|---|
| Przegląd kodu albo bezpieczeństwa znalazł coś, o czym wykonawca powinien był wiedzieć | reguła obszaru; jeśli to trzeci raz w tej samej roli, definicja agenta |
| Testy zielone lokalnie, czerwone w CI | `.claude/rules/tests.md` |
| Błąd wyszedł dopiero po scaleniu albo na serwerze | reguła obszaru i test, który go odtwarza |
| Właściciel poprawił wynik („nie tak, tylko tak") | zasady produktu, jeśli dotyczy więcej niż jednej funkcji; inaczej dokumentacja funkcji |
| Właściciel podjął decyzję | zasady produktu albo dokumentacja funkcji, z datą |
| Agent trafił na pytanie produktowe bez odpowiedzi | punkt 6 [raportu](raport-wykonania.md); po odpowiedzi właściciela jak wyżej |
| Agent odkrył, jak coś działa (technicznie albo biznesowo), i nie wynika to z kodu | pamięć agenta |
| Ten sam fakt jest w pamięci trzech agentów | reguła albo zasady produktu; notatki w pamięci znikają |
| Zlecenie było niejasne i agent zgadywał | [karta zlecenia](karta-zlecenia.md): doprecyzować wzór |

Sprawdzian przed zapisaniem: **czy agent, który to przeczyta, uniknie błędu?** Jeśli zapis tylko
opisuje, co się wydarzyło, jest kroniką, a nie lekcją. Kronika jest w historii gita.

## Kto co robi

**Agent, przed raportem.** Zapisuje w swojej pamięci to, co nie było oczywiste: jedną lekcję
techniczną i jeden fakt biznesowy, jeśli się pojawiły. Jeden fakt na notatkę, z powodem.
`MEMORY.md` jest spisem jednowierszowych odsyłaczy, nie dziennikiem.

**Role tylko do odczytu** (przegląd kodu, interfejsu, bezpieczeństwa, infrastruktury, research)
nie zapisują niczego: nie mają narzędzi do zapisu i tak ma zostać. Lekcję oddają w punkcie 5
raportu, a zapisuje ją koordynator, w pamięci tej roli albo w regule.

**Koordynator, po każdym scaleniu.** Odpowiada na trzy pytania i zapisuje odpowiedzi w tej
samej turze:

1. Co znalazły przeglądy, czego wykonawca powinien był wiedzieć z góry?
2. Co zdecydował albo poprawił właściciel?
3. Co w tym obszarze działa teraz inaczej, niż mówi dokumentacja?

**Koordynator, raz w miesiącu.** Przegląda pamięć agentów: usuwa notatki nieaktualne, łączy
powtórzone, przenosi do reguł to, co powinien wiedzieć każdy. Pilnuje, żeby indeks `MEMORY.md`
miał jedną linię na notatkę: z długiego indeksu agent dostaje tylko początek.

**Opiekun obszaru (`area-steward`), raz w miesiącu i przed większą pracą.** Porównuje
[kartę obszaru](../obszary/README.md) z kodem i dokumentacją. Mówi, który niezmiennik stracił
test, która strona opisuje coś, czego kod już nie robi, i co o obszarze powinien wiedzieć
następny agent. Proponuje zgłoszenia i poprawki karty; koordynator sprawdza je w kodzie i dopiero
wtedy zapisuje.

## Droga notatki do repozytorium

Agent zapisuje pamięć w katalogu, w którym startuje sesja. Notatka staje się trwała dopiero
w repozytorium:

1. Start sesji zgłasza, ile notatek czeka.
2. `scripts/local/agent-memory-pr.sh --check` wypisuje je do przeczytania; to samo polecenie bez
   `--check` przygotowuje gałąź z samą pamięcią. Niczego nie publikuje.
3. Koordynator czyta każdą notatkę przed PR-em.

**Repozytorium jest publiczne.** Do pamięci agenta nie trafia nic o czyimkolwiek komputerze,
żadna nienaprawiona słabość, żadne dane osób ani firm. Skrypt odrzuca typowe wzorce (ścieżki
katalogów domowych, adresy prywatne, adresy e-mail, klucze i tokeny), ale nie rozpozna nazwiska
ani hasła zapisanego zwykłym zdaniem. Za treść odpowiada czytający. Linię odrzuconą niesłusznie
przepuszcza `--allow <plik>`; klucza ani tokenu nie przepuszcza nic.

## Po czym poznać, że uczenie działa

- To samo znalezisko przeglądu nie wraca w kolejnych zmianach tej samej roli.
- Jedna runda poprawek po przeglądzie wystarcza coraz częściej.
- W punkcie 6 raportów nie powtarzają się te same pytania.
- Agent powołuje się w raporcie na własną notatkę albo zasadę produktu, zamiast ustalać fakt od nowa.

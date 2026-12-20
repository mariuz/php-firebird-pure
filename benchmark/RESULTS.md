# Benchmark results

Written by `benchmark/report.php` from the files in `benchmark/results/`. Do not edit; run `benchmark/run.sh` again.

- Machine: Intel(R) Core(TM) i7-9700K CPU @ 3.60GHz, 8 cores, 15.6 GB of memory visible to the containers, Linux 6.18.58.1-microsoft-standard-WSL2 (x86_64).
- PHP: 8.6.1 ZTS, Linux. Client and server each run in a Docker container on the same host, connected over a Docker bridge network (TCP).
- Measured on 2026-12-20 (UTC).
- The machine was not idle: its 1-minute load average when the runs started was between 2.6 and 18.2 (8 cores), from other work on the same host. Expect the ranges to be wider than on a quiet machine.
- Every test runs once as a warm-up and then 5 times (3 times if the warm-up took more than 5 seconds). The tables show the median, and the fastest and slowest run in brackets.
- Wall time is what a program waits. Client CPU time is user + system time of the PHP process only; the rest of the wall time is the server and the network.

## LI-V3.0.14.33856 Firebird 3.0

| Driver | Version | Protocol | Wire encryption | Wire compression | Authentication |
|---|---|---|---|---|---|
| pdo_firebird | pdo_firebird 8.6.1, client library LI-V6.3.4.1812 Firebird 5.0 | P15 | not reported by this server | not reported by this server | Srp |
| php-firebird | php-firebird (interbase extension) 6.1.1 | P15 | not reported by this server | not reported by this server | Srp |
| pure, PDO API | firebird-pure 0.1.0 (FirebirdPure\PDO), ext-gmp | P15 | not reported by this server | not reported by this server | Srp |
| pure, ibase API | firebird-pure 0.1.0 (ibase_* functions), ext-gmp | P15 | not reported by this server | not reported by this server | Srp |
| pure, no wrapper | firebird-pure 0.1.0 (FirebirdPure\Connection), ext-gmp | P15 | not reported by this server | not reported by this server | Srp |
| pure, PDO API, JIT | firebird-pure 0.1.0 (FirebirdPure\PDO), ext-gmp, opcache JIT (tracing) | P15 | not reported by this server | not reported by this server | Srp |
| pure, PDO API, compressed | firebird-pure 0.1.0 (FirebirdPure\PDO), ext-gmp | P15 | not reported by this server | not reported by this server | Srp |

### Wall time, milliseconds

| Test | pdo_firebird | php-firebird | pure, PDO API | pure, ibase API | pure, no wrapper | pure, PDO API, JIT | pure, PDO API, compressed |
|---|---:|---:|---:|---:|---:|---:|---:|
| Connect, attach, detach | **19.8** (16.7 – 30.5) | **10.2** (9.77 – 13.5) | **20.2** (11.2 – 20.6) | **11.3** (9.60 – 12.4) | **13.2** (6.80 – 18.2) | **13.7** (11.1 – 18.8) | **12.4** (7.97 – 17.4) |
| 1,000 × SELECT 1 FROM RDB\$DATABASE, a new statement each time | **535** (268 – 865) | **322** (297 – 354) | **573** (517 – 817) | **456** (350 – 609) | **2,141** (355 – 10,330) | **531** (312 – 632) | **425** (353 – 716) |
| 1,000 × one prepared SELECT with a parameter | **189** (85.3 – 276) | **115** (94.3 – 266) | **161** (106 – 367) | **175** (118 – 217) | **233** (159 – 282) | **98.9** (97.1 – 145) | **207** (114 – 300) |
| Insert 5,000 rows, 9 parameters, one prepared statement, commit | **2,082** (1,463 – 3,770) | **1,300** (1,049 – 1,814) | **1,220** (1,102 – 2,142) | **1,296** (1,036 – 1,797) | **1,479** (1,096 – 5,401) | **1,828** (934 – 4,875) | **964** (873 – 985) |
| Fetch 10,000 rows, 8 columns of mixed types | **102** (89.2 – 109) | **104** (78.5 – 129) | **216** (160 – 250) | **148** (134 – 161) | **175** (142 – 264) | **165** (162 – 180) | **120** (109 – 124) |
| Fetch 100,000 rows, 8 columns of mixed types | **854** (626 – 961) | **1,238** (825 – 1,944) | **1,752** (1,520 – 2,053) | **1,660** (1,553 – 1,925) | **1,748** (1,478 – 1,959) | **1,160** (1,080 – 1,554) | **1,232** (1,191 – 1,297) |
| Fetch 2,000 rows, each with a text BLOB of 500 characters | **295** (262 – 369) | **310** (258 – 397) | **582** (523 – 591) | **660** (534 – 734) | **750** (487 – 1,138) | **633** (512 – 696) | **605** (387 – 772) |
| Write a 1 MB BLOB, commit | **359** (330 – 387) | **564** (443 – 3,268) | **436** (402 – 615) | **617** (477 – 879) | **2,260** (1,222 – 9,816) | **614** (409 – 832) | **1,012** (840 – 1,498) |
| Read a 1 MB BLOB | **42.1** (29.7 – 50.8) | **35.9** (23.5 – 43.7) | **136** (88.6 – 178) | **139** (119 – 213) | **204** (153 – 1,044) | **63.3** (47.4 – 92.9) | **170** (141 – 246) |
| Write a 10 MB BLOB, commit | **5,361** (3,801 – 9,022) | **12,411** (5,506 – 22,212) | **7,352** (6,851 – 11,331) | **5,455** (4,321 – 8,763) | **4,953** (3,995 – 5,911) | **5,543** (4,061 – 16,345) | **6,562** (5,640 – 17,657) |
| Read a 10 MB BLOB | **193** (138 – 223) | **159** (134 – 202) | **1,098** (958 – 1,197) | **936** (901 – 961) | **1,437** (1,093 – 2,138) | **678** (560 – 823) | **904** (825 – 1,111) |

### Client CPU time, milliseconds

| Test | pdo_firebird | php-firebird | pure, PDO API | pure, ibase API | pure, no wrapper | pure, PDO API, JIT | pure, PDO API, compressed |
|---|---:|---:|---:|---:|---:|---:|---:|
| Connect, attach, detach | **4.69** (3.86 – 7.15) | **3.92** (3.87 – 5.05) | **1.14** (1.12 – 1.58) | **1.06** (0.99 – 1.16) | **1.18** (0.99 – 1.20) | **1.40** (1.23 – 1.57) | **1.18** (1.07 – 1.46) |
| 1,000 × SELECT 1 FROM RDB\$DATABASE, a new statement each time | **97.1** (78.2 – 104) | **113** (103 – 116) | **169** (156 – 284) | **151** (127 – 162) | **149** (122 – 180) | **113** (97.6 – 121) | **122** (116 – 125) |
| 1,000 × one prepared SELECT with a parameter | **39.0** (30.7 – 74.5) | **33.8** (33.3 – 37.2) | **54.5** (53.0 – 104) | **57.2** (51.2 – 63.3) | **66.9** (50.5 – 86.1) | **39.6** (33.4 – 41.5) | **55.4** (46.5 – 62.8) |
| Insert 5,000 rows, 9 parameters, one prepared statement, commit | **279** (269 – 319) | **273** (264 – 294) | **369** (335 – 503) | **361** (329 – 403) | **357** (330 – 426) | **218** (202 – 255) | **316** (300 – 331) |
| Fetch 10,000 rows, 8 columns of mixed types | **42.5** (37.5 – 43.4) | **46.9** (46.5 – 48.4) | **125** (113 – 169) | **113** (102 – 126) | **110** (107 – 119) | **65.9** (58.8 – 72.5) | **56.2** (55.7 – 58.0) |
| Fetch 100,000 rows, 8 columns of mixed types | **410** (361 – 435) | **500** (485 – 670) | **1,143** (1,116 – 1,369) | **1,104** (1,046 – 1,167) | **1,192** (1,046 – 1,411) | **616** (588 – 643) | **599** (570 – 654) |
| Fetch 2,000 rows, each with a text BLOB of 500 characters | **108** (97.5 – 133) | **110** (104 – 115) | **223** (209 – 226) | **248** (211 – 255) | **233** (212 – 417) | **132** (122 – 186) | **166** (139 – 182) |
| Write a 1 MB BLOB, commit | **5.25** (4.28 – 6.05) | **5.31** (4.45 – 6.64) | **79.5** (76.0 – 102) | **79.3** (79.1 – 95.9) | **93.3** (77.0 – 115) | **30.4** (29.2 – 54.1) | **118** (105 – 133) |
| Read a 1 MB BLOB | **10.5** (8.33 – 11.7) | **7.27** (7.00 – 7.90) | **82.4** (78.9 – 88.4) | **85.4** (78.3 – 97.8) | **81.8** (80.0 – 168) | **35.1** (32.8 – 42.0) | **101** (92.6 – 148) |
| Write a 10 MB BLOB, commit | **41.7** (39.3 – 52.3) | **46.4** (45.7 – 78.9) | **979** (900 – 1,006) | **828** (818 – 1,057) | **767** (736 – 1,134) | **294** (278 – 329) | **1,199** (1,141 – 1,303) |
| Read a 10 MB BLOB | **75.6** (72.4 – 102) | **72.3** (70.0 – 75.9) | **844** (810 – 875) | **850** (826 – 874) | **839** (828 – 846) | **320** (315 – 381) | **752** (709 – 919) |

## LI-V4.0.7.3271 Firebird 4.0

| Driver | Version | Protocol | Wire encryption | Wire compression | Authentication |
|---|---|---|---|---|---|
| pdo_firebird | pdo_firebird 8.6.1, client library LI-V6.3.4.1812 Firebird 5.0 | P17 | ChaCha64 | no | Srp256 |
| php-firebird | php-firebird (interbase extension) 6.1.1 | P17 | ChaCha64 | no | Srp256 |
| pure, PDO API | firebird-pure 0.1.0 (FirebirdPure\PDO), ext-gmp | P17 | ChaCha64 | no | Srp256 |
| pure, ibase API | firebird-pure 0.1.0 (ibase_* functions), ext-gmp | P17 | ChaCha64 | no | Srp256 |
| pure, no wrapper | firebird-pure 0.1.0 (FirebirdPure\Connection), ext-gmp | P17 | ChaCha64 | no | Srp256 |
| pure, PDO API, JIT | firebird-pure 0.1.0 (FirebirdPure\PDO), ext-gmp, opcache JIT (tracing) | P17 | ChaCha64 | no | Srp256 |
| pure, PDO API, compressed | firebird-pure 0.1.0 (FirebirdPure\PDO), ext-gmp | P17 | ChaCha64 | zlib | Srp256 |

### Wall time, milliseconds

| Test | pdo_firebird | php-firebird | pure, PDO API | pure, ibase API | pure, no wrapper | pure, PDO API, JIT | pure, PDO API, compressed |
|---|---:|---:|---:|---:|---:|---:|---:|
| Connect, attach, detach | **43.1** (21.2 – 60.2) | **9.03** (8.77 – 9.51) | **7.01** (6.82 – 7.09) | **6.78** (6.55 – 8.99) | **6.34** (6.27 – 6.62) | **7.37** (6.84 – 8.36) | **6.80** (6.64 – 6.92) |
| 1,000 × SELECT 1 FROM RDB\$DATABASE, a new statement each time | **322** (258 – 432) | **451** (430 – 525) | **402** (395 – 425) | **446** (412 – 1,449) | **391** (388 – 410) | **2,856** (380 – 25,777) | **460** (449 – 485) |
| 1,000 × one prepared SELECT with a parameter | **91.9** (87.0 – 133) | **152** (138 – 157) | **165** (152 – 190) | **175** (162 – 186) | **156** (151 – 177) | **143** (141 – 149) | **169** (164 – 204) |
| Insert 5,000 rows, 9 parameters, one prepared statement, commit | **2,250** (2,157 – 2,644) | **1,565** (1,488 – 1,619) | **1,094** (1,016 – 1,120) | **2,274** (1,222 – 2,403) | **1,153** (1,080 – 1,216) | **917** (905 – 953) | **1,053** (1,028 – 1,091) |
| Fetch 10,000 rows, 8 columns of mixed types | **88.2** (69.7 – 112) | **40.4** (39.0 – 41.3) | **36.9** (35.3 – 37.9) | **38.1** (32.4 – 58.5) | **28.5** (27.3 – 30.9) | **31.6** (28.8 – 34.6) | **67.1** (65.3 – 67.6) |
| Fetch 100,000 rows, 8 columns of mixed types | **357** (310 – 386) | **396** (393 – 405) | **315** (306 – 349) | **264** (250 – 392) | **251** (239 – 269) | **242** (238 – 246) | **633** (622 – 685) |
| Fetch 2,000 rows, each with a text BLOB of 500 characters | **497** (427 – 661) | **393** (385 – 406) | **380** (376 – 432) | **374** (363 – 385) | **438** (400 – 510) | **402** (391 – 467) | **473** (462 – 510) |
| Write a 1 MB BLOB, commit | **387** (355 – 469) | **335** (316 – 343) | **334** (320 – 353) | **507** (442 – 535) | **459** (363 – 473) | **294** (199 – 446) | **234** (224 – 241) |
| Read a 1 MB BLOB | **15.7** (15.1 – 21.9) | **25.1** (19.2 – 35.7) | **12.8** (11.9 – 16.0) | **49.2** (32.9 – 79.6) | **12.0** (11.7 – 12.7) | **15.9** (14.6 – 16.7) | **36.7** (35.1 – 37.5) |
| Write a 10 MB BLOB, commit | **3,157** (2,914 – 3,540) | **2,966** (2,813 – 3,415) | **2,817** (2,740 – 3,069) | **3,590** (2,953 – 4,264) | **3,866** (3,338 – 6,437) | **4,056** (2,276 – 119,089) | **3,809** (3,122 – 8,389) |
| Read a 10 MB BLOB | **127** (111 – 261) | **91.4** (87.0 – 94.1) | **107** (102 – 109) | **107** (105 – 111) | **104** (102 – 107) | **113** (111 – 116) | **343** (326 – 461) |
| Fetch 10,000 rows of INT128, DECFLOAT(34), TIMESTAMP WITH TIME ZONE | **30.3** (29.6 – 31.0) | **38.6** (38.0 – 39.8) | **61.0** (59.8 – 61.7) | **64.4** (60.7 – 99.9) | **57.8** (57.0 – 58.7) | **37.3** (35.5 – 39.2) | **89.2** (85.9 – 130) |

### Client CPU time, milliseconds

| Test | pdo_firebird | php-firebird | pure, PDO API | pure, ibase API | pure, no wrapper | pure, PDO API, JIT | pure, PDO API, compressed |
|---|---:|---:|---:|---:|---:|---:|---:|
| Connect, attach, detach | **2.78** (2.64 – 4.66) | **2.56** (2.50 – 2.78) | **1.11** (1.01 – 1.15) | **1.10** (0.99 – 1.22) | **0.87** (0.85 – 0.94) | **1.14** (1.03 – 2.17) | **1.07** (1.05 – 1.13) |
| 1,000 × SELECT 1 FROM RDB\$DATABASE, a new statement each time | **102** (84.8 – 137) | **159** (156 – 192) | **149** (146 – 153) | **161** (149 – 527) | **136** (133 – 146) | **148** (123 – 237) | **177** (167 – 180) |
| 1,000 × one prepared SELECT with a parameter | **32.9** (30.0 – 39.8) | **49.2** (48.6 – 49.9) | **65.0** (62.7 – 68.6) | **71.9** (67.2 – 82.7) | **62.1** (59.9 – 67.0) | **53.6** (52.2 – 55.5) | **71.4** (69.7 – 87.8) |
| Insert 5,000 rows, 9 parameters, one prepared statement, commit | **442** (406 – 445) | **459** (449 – 500) | **327** (323 – 360) | **746** (351 – 791) | **332** (313 – 358) | **282** (272 – 287) | **391** (386 – 402) |
| Fetch 10,000 rows, 8 columns of mixed types | **45.8** (40.9 – 57.1) | **38.4** (37.4 – 39.5) | **31.6** (30.9 – 32.8) | **34.2** (28.5 – 42.6) | **24.1** (23.7 – 25.8) | **26.6** (25.1 – 29.7) | **33.0** (31.8 – 33.2) |
| Fetch 100,000 rows, 8 columns of mixed types | **333** (294 – 350) | **381** (375 – 392) | **282** (279 – 329) | **240** (231 – 334) | **226** (219 – 236) | **227** (225 – 230) | **316** (313 – 347) |
| Fetch 2,000 rows, each with a text BLOB of 500 characters | **195** (165 – 262) | **159** (156 – 162) | **177** (173 – 207) | **178** (174 – 182) | **199** (188 – 262) | **166** (163 – 198) | **211** (206 – 225) |
| Write a 1 MB BLOB, commit | **7.31** (5.35 – 8.01) | **5.26** (5.19 – 5.62) | **3.50** (3.35 – 3.74) | **17.4** (3.96 – 19.2) | **2.58** (2.37 – 2.80) | **3.49** (2.74 – 20.1) | **24.1** (24.0 – 25.5) |
| Read a 1 MB BLOB | **8.81** (8.66 – 9.04) | **8.47** (7.97 – 15.3) | **6.90** (6.38 – 6.93) | **29.4** (19.0 – 43.8) | **6.57** (6.39 – 6.66) | **8.03** (7.52 – 8.63) | **8.29** (7.59 – 8.46) |
| Write a 10 MB BLOB, commit | **43.2** (41.6 – 44.0) | **43.4** (41.7 – 44.8) | **25.9** (25.2 – 28.0) | **47.9** (31.8 – 172) | **37.8** (28.3 – 113) | **25.4** (18.9 – 51.8) | **243** (234 – 929) |
| Read a 10 MB BLOB | **81.8** (78.1 – 204) | **67.0** (66.6 – 68.5) | **70.7** (67.3 – 76.0) | **70.9** (69.4 – 73.7) | **68.0** (67.1 – 71.1) | **72.4** (72.0 – 76.2) | **82.3** (80.9 – 113) |
| Fetch 10,000 rows of INT128, DECFLOAT(34), TIMESTAMP WITH TIME ZONE | **24.5** (23.9 – 25.4) | **35.3** (35.1 – 35.6) | **56.4** (56.0 – 57.4) | **58.3** (57.3 – 92.2) | **54.2** (53.8 – 54.6) | **33.2** (31.8 – 33.7) | **59.6** (59.0 – 67.1) |

## LI-V5.0.4.1812 Firebird 5.0

| Driver | Version | Protocol | Wire encryption | Wire compression | Authentication |
|---|---|---|---|---|---|
| pdo_firebird | pdo_firebird 8.6.1, client library LI-V6.3.4.1812 Firebird 5.0 | P19 | ChaCha64 | no | Srp256 |
| php-firebird | php-firebird (interbase extension) 6.1.1 | P19 | ChaCha64 | no | Srp256 |
| pure, PDO API | firebird-pure 0.1.0 (FirebirdPure\PDO), ext-gmp | P19 | ChaCha64 | no | Srp256 |
| pure, ibase API | firebird-pure 0.1.0 (ibase_* functions), ext-gmp | P19 | ChaCha64 | no | Srp256 |
| pure, no wrapper | firebird-pure 0.1.0 (FirebirdPure\Connection), ext-gmp | P19 | ChaCha64 | no | Srp256 |
| pure, PDO API, JIT | firebird-pure 0.1.0 (FirebirdPure\PDO), ext-gmp, opcache JIT (tracing) | P19 | ChaCha64 | no | Srp256 |
| pure, PDO API, compressed | firebird-pure 0.1.0 (FirebirdPure\PDO), ext-gmp | P19 | ChaCha64 | zlib | Srp256 |

### Wall time, milliseconds

| Test | pdo_firebird | php-firebird | pure, PDO API | pure, ibase API | pure, no wrapper | pure, PDO API, JIT | pure, PDO API, compressed |
|---|---:|---:|---:|---:|---:|---:|---:|
| Connect, attach, detach | **64.1** (57.2 – 83.3) | **8.59** (8.16 – 8.72) | **6.52** (6.35 – 6.58) | **7.03** (6.87 – 7.29) | **6.26** (6.07 – 6.57) | **7.26** (6.34 – 8.65) | **6.79** (6.58 – 7.25) |
| 1,000 × SELECT 1 FROM RDB\$DATABASE, a new statement each time | **320** (314 – 335) | **415** (395 – 599) | **375** (361 – 392) | **378** (360 – 408) | **471** (338 – 1,092) | **488** (383 – 524) | **391** (331 – 452) |
| 1,000 × one prepared SELECT with a parameter | **163** (160 – 256) | **150** (146 – 159) | **169** (156 – 173) | **154** (153 – 157) | **151** (149 – 152) | **264** (149 – 431) | **171** (161 – 174) |
| Insert 5,000 rows, 9 parameters, one prepared statement, commit | **2,570** (1,818 – 2,615) | **1,560** (1,504 – 1,887) | **1,059** (1,046 – 1,229) | **1,135** (990 – 1,363) | **1,094** (926 – 1,956) | **3,256** (2,028 – 4,115) | **1,497** (1,175 – 1,781) |
| Fetch 10,000 rows, 8 columns of mixed types | **131** (65.8 – 197) | **40.3** (39.8 – 58.3) | **36.8** (34.8 – 38.2) | **35.6** (33.9 – 36.5) | **30.7** (30.0 – 32.8) | **49.6** (40.3 – 53.5) | **89.6** (76.5 – 93.0) |
| Fetch 100,000 rows, 8 columns of mixed types | **305** (301 – 316) | **402** (395 – 410) | **339** (310 – 369) | **296** (262 – 314) | **261** (246 – 271) | **333** (291 – 676) | **746** (658 – 792) |
| Fetch 2,000 rows, each with a text BLOB of 500 characters | **17.5** (16.9 – 27.1) | **16.5** (14.9 – 17.0) | **20.9** (19.4 – 40.5) | **17.5** (17.0 – 18.7) | **19.1** (17.7 – 21.0) | **37.0** (22.3 – 52.8) | **65.5** (27.2 – 89.9) |
| Write a 1 MB BLOB, commit | **549** (329 – 595) | **317** (313 – 338) | **370** (308 – 417) | **229** (218 – 233) | **350** (305 – 572) | **1,297** (926 – 2,087) | **833** (686 – 1,018) |
| Read a 1 MB BLOB | **42.7** (41.8 – 61.5) | **12.3** (11.3 – 16.7) | **12.8** (11.7 – 13.2) | **12.7** (12.2 – 15.6) | **46.9** (44.2 – 53.2) | **21.0** (19.2 – 33.5) | **48.2** (45.2 – 57.0) |
| Write a 10 MB BLOB, commit | **4,571** (3,578 – 4,904) | **3,106** (2,155 – 4,822) | **3,186** (2,734 – 4,272) | **3,132** (3,027 – 3,164) | **10,210** (4,061 – 16,597) | **17,937** (11,101 – 24,614) | **13,825** (11,180 – 15,111) |
| Read a 10 MB BLOB | **94.3** (88.4 – 383) | **96.4** (92.4 – 111) | **117** (113 – 128) | **109** (107 – 114) | **129** (114 – 197) | **116** (109 – 142) | **350** (348 – 381) |
| Fetch 10,000 rows of INT128, DECFLOAT(34), TIMESTAMP WITH TIME ZONE | **29.8** (29.1 – 33.8) | **40.2** (39.2 – 40.8) | **64.5** (62.1 – 67.4) | **61.9** (60.6 – 225) | **71.3** (64.9 – 93.2) | **48.2** (43.4 – 56.9) | **98.2** (87.6 – 108) |

### Client CPU time, milliseconds

| Test | pdo_firebird | php-firebird | pure, PDO API | pure, ibase API | pure, no wrapper | pure, PDO API, JIT | pure, PDO API, compressed |
|---|---:|---:|---:|---:|---:|---:|---:|
| Connect, attach, detach | **15.2** (15.1 – 16.2) | **2.42** (2.29 – 2.46) | **0.98** (0.97 – 1.00) | **1.10** (1.07 – 1.18) | **0.87** (0.83 – 0.91) | **1.24** (0.96 – 2.45) | **1.08** (1.03 – 1.16) |
| 1,000 × SELECT 1 FROM RDB\$DATABASE, a new statement each time | **123** (121 – 130) | **154** (152 – 219) | **146** (142 – 154) | **147** (138 – 162) | **200** (130 – 389) | **143** (139 – 180) | **157** (140 – 184) |
| 1,000 × one prepared SELECT with a parameter | **53.5** (53.4 – 96.4) | **50.3** (48.8 – 50.9) | **62.9** (62.0 – 66.6) | **64.9** (64.6 – 65.1) | **59.5** (58.9 – 59.7) | **96.5** (55.4 – 157) | **70.8** (66.9 – 72.7) |
| Insert 5,000 rows, 9 parameters, one prepared statement, commit | **626** (473 – 786) | **487** (447 – 568) | **332** (329 – 373) | **415** (348 – 473) | **323** (310 – 737) | **465** (362 – 638) | **407** (350 – 464) |
| Fetch 10,000 rows, 8 columns of mixed types | **118** (54.7 – 186) | **38.5** (37.9 – 44.1) | **31.1** (30.5 – 31.7) | **30.0** (29.6 – 31.2) | **25.6** (25.0 – 26.4) | **32.3** (29.2 – 39.1) | **40.3** (39.1 – 40.8) |
| Fetch 100,000 rows, 8 columns of mixed types | **294** (289 – 300) | **393** (385 – 408) | **303** (283 – 333) | **275** (243 – 290) | **238** (222 – 247) | **279** (259 – 405) | **371** (329 – 403) |
| Fetch 2,000 rows, each with a text BLOB of 500 characters | **11.8** (11.7 – 18.2) | **12.1** (11.7 – 12.3) | **12.1** (11.0 – 21.1) | **9.63** (9.19 – 9.93) | **9.85** (9.67 – 12.4) | **8.51** (7.79 – 9.72) | **6.01** (5.93 – 7.09) |
| Write a 1 MB BLOB, commit | **37.0** (7.51 – 48.9) | **5.32** (5.11 – 5.95) | **3.45** (3.02 – 3.84) | **3.28** (3.11 – 3.35) | **9.33** (3.18 – 9.63) | **3.51** (3.23 – 5.08) | **43.6** (27.7 – 77.5) |
| Read a 1 MB BLOB | **28.0** (27.7 – 39.4) | **7.17** (7.11 – 7.20) | **6.74** (6.57 – 6.79) | **6.80** (6.24 – 7.43) | **28.9** (26.7 – 32.2) | **7.67** (6.85 – 8.02) | **11.2** (10.5 – 14.8) |
| Write a 10 MB BLOB, commit | **203** (118 – 263) | **45.0** (42.0 – 55.8) | **30.0** (25.2 – 45.3) | **28.2** (24.4 – 54.1) | **73.5** (36.7 – 85.7) | **31.7** (26.9 – 41.5) | **250** (240 – 261) |
| Read a 10 MB BLOB | **69.9** (66.2 – 268) | **68.3** (67.4 – 69.0) | **78.9** (76.4 – 85.4) | **74.7** (68.1 – 76.4) | **83.8** (74.0 – 118) | **76.1** (67.3 – 89.5) | **89.7** (85.0 – 95.9) |
| Fetch 10,000 rows of INT128, DECFLOAT(34), TIMESTAMP WITH TIME ZONE | **24.1** (23.7 – 26.2) | **35.5** (35.2 – 36.0) | **59.3** (58.0 – 63.0) | **57.0** (56.1 – 190) | **62.7** (60.5 – 86.9) | **37.6** (35.2 – 40.9) | **61.3** (58.4 – 70.4) |

## LI-T6.0.0.2610 Firebird 6.0 ab8ca77

| Driver | Version | Protocol | Wire encryption | Wire compression | Authentication |
|---|---|---|---|---|---|
| pdo_firebird | pdo_firebird 8.6.1, client library LI-V6.3.4.1812 Firebird 5.0 | P19 | ChaCha64 | no | Srp256 |
| php-firebird | php-firebird (interbase extension) 6.1.1 | P19 | ChaCha64 | no | Srp256 |
| pure, PDO API | firebird-pure 0.1.0 (FirebirdPure\PDO), ext-gmp | P19 | ChaCha64 | no | Srp256 |
| pure, ibase API | firebird-pure 0.1.0 (ibase_* functions), ext-gmp | P19 | ChaCha64 | no | Srp256 |
| pure, no wrapper | firebird-pure 0.1.0 (FirebirdPure\Connection), ext-gmp | P19 | ChaCha64 | no | Srp256 |
| pure, PDO API, JIT | firebird-pure 0.1.0 (FirebirdPure\PDO), ext-gmp, opcache JIT (tracing) | P19 | ChaCha64 | no | Srp256 |
| pure, PDO API, compressed | firebird-pure 0.1.0 (FirebirdPure\PDO), ext-gmp | P19 | ChaCha64 | zlib | Srp256 |

### Wall time, milliseconds

| Test | pdo_firebird | php-firebird | pure, PDO API | pure, ibase API | pure, no wrapper | pure, PDO API, JIT | pure, PDO API, compressed |
|---|---:|---:|---:|---:|---:|---:|---:|
| Connect, attach, detach | **9.53** (8.59 – 10.9) | **7.05** (6.82 – 7.19) | **5.32** (5.11 – 5.35) | **27.1** (27.0 – 28.7) | **4.95** (4.84 – 5.47) | **5.06** (5.00 – 6.24) | **4.89** (4.85 – 4.98) |
| 1,000 × SELECT 1 FROM RDB\$DATABASE, a new statement each time | **308** (304 – 318) | **391** (389 – 422) | **365** (352 – 388) | **359** (351 – 401) | **362** (359 – 388) | **343** (333 – 357) | **390** (378 – 525) |
| 1,000 × one prepared SELECT with a parameter | **156** (149 – 162) | **142** (141 – 187) | **172** (166 – 191) | **165** (146 – 175) | **157** (151 – 167) | **156** (144 – 161) | **172** (171 – 202) |
| Insert 5,000 rows, 9 parameters, one prepared statement, commit | **1,737** (1,622 – 1,965) | **1,619** (1,579 – 1,688) | **1,190** (1,105 – 1,229) | **1,981** (1,508 – 3,125) | **1,288** (1,271 – 1,453) | **1,230** (1,163 – 1,273) | **2,616** (1,802 – 3,242) |
| Fetch 10,000 rows, 8 columns of mixed types | **52.3** (45.8 – 149) | **43.5** (41.6 – 43.9) | **34.1** (33.7 – 35.1) | **38.7** (31.6 – 63.2) | **67.5** (64.8 – 76.6) | **29.3** (28.3 – 31.1) | **96.2** (78.2 – 191) |
| Fetch 100,000 rows, 8 columns of mixed types | **278** (278 – 280) | **401** (401 – 413) | **304** (294 – 362) | **252** (247 – 328) | **571** (407 – 641) | **255** (243 – 266) | **610** (574 – 1,542) |
| Fetch 2,000 rows, each with a text BLOB of 500 characters | **18.0** (16.9 – 19.5) | **17.3** (16.5 – 17.8) | **18.5** (17.2 – 19.3) | **18.1** (17.5 – 19.0) | **19.5** (18.2 – 20.5) | **18.4** (17.5 – 18.9) | **46.0** (25.2 – 109) |
| Write a 1 MB BLOB, commit | **690** (527 – 914) | **483** (471 – 506) | **492** (488 – 519) | **1,041** (729 – 1,374) | **692** (674 – 720) | **624** (616 – 750) | **1,166** (828 – 1,379) |
| Read a 1 MB BLOB | **26.3** (25.3 – 26.6) | **12.4** (10.9 – 24.7) | **12.8** (11.5 – 12.9) | **18.3** (15.6 – 19.8) | **12.8** (12.3 – 13.4) | **12.4** (11.7 – 13.4) | **104** (54.0 – 197) |
| Write a 10 MB BLOB, commit | **10,200** (9,272 – 10,583) | **6,873** (6,721 – 7,211) | **7,641** (6,569 – 14,670) | **8,809** (7,834 – 9,578) | **6,201** (5,975 – 7,862) | **6,580** (6,492 – 12,890) | **10,836** (8,926 – 11,259) |
| Read a 10 MB BLOB | **241** (101 – 340) | **203** (155 – 376) | **112** (105 – 122) | **106** (104 – 110) | **108** (105 – 119) | **171** (114 – 231) | **347** (307 – 492) |
| Fetch 10,000 rows of INT128, DECFLOAT(34), TIMESTAMP WITH TIME ZONE | **49.6** (38.8 – 116) | **114** (84.0 – 197) | **138** (60.9 – 228) | **61.0** (59.7 – 61.9) | **66.3** (57.2 – 67.7) | **36.6** (35.2 – 51.2) | **90.4** (79.9 – 513) |

### Client CPU time, milliseconds

| Test | pdo_firebird | php-firebird | pure, PDO API | pure, ibase API | pure, no wrapper | pure, PDO API, JIT | pure, PDO API, compressed |
|---|---:|---:|---:|---:|---:|---:|---:|
| Connect, attach, detach | **2.53** (2.42 – 2.60) | **2.45** (2.43 – 2.57) | **0.99** (0.96 – 1.05) | **5.29** (4.95 – 5.81) | **0.90** (0.88 – 1.00) | **0.96** (0.88 – 1.94) | **0.92** (0.91 – 0.95) |
| 1,000 × SELECT 1 FROM RDB\$DATABASE, a new statement each time | **123** (120 – 124) | **152** (149 – 156) | **143** (137 – 164) | **141** (135 – 152) | **134** (133 – 141) | **122** (120 – 123) | **155** (153 – 197) |
| 1,000 × one prepared SELECT with a parameter | **53.0** (50.8 – 55.2) | **49.6** (49.1 – 49.9) | **67.2** (63.0 – 75.8) | **62.7** (59.8 – 65.5) | **59.6** (58.8 – 60.3) | **52.5** (51.4 – 55.2) | **70.4** (69.4 – 76.9) |
| Insert 5,000 rows, 9 parameters, one prepared statement, commit | **457** (421 – 483) | **447** (434 – 476) | **327** (313 – 336) | **388** (324 – 658) | **325** (305 – 340) | **272** (264 – 298) | **469** (381 – 624) |
| Fetch 10,000 rows, 8 columns of mixed types | **46.6** (40.3 – 138) | **39.9** (39.4 – 40.2) | **30.8** (30.5 – 31.0) | **33.3** (26.3 – 56.7) | **29.7** (28.7 – 30.6) | **24.2** (24.1 – 25.8) | **39.7** (38.9 – 52.3) |
| Fetch 100,000 rows, 8 columns of mixed types | **275** (275 – 278) | **396** (394 – 406) | **291** (284 – 346) | **232** (230 – 292) | **329** (278 – 346) | **231** (224 – 235) | **305** (291 – 773) |
| Fetch 2,000 rows, each with a text BLOB of 500 characters | **11.7** (11.6 – 11.9) | **11.9** (11.9 – 12.1) | **10.1** (9.99 – 10.4) | **9.46** (9.36 – 10.4) | **10.0** (9.59 – 10.5) | **7.02** (6.88 – 7.12) | **6.53** (5.56 – 17.4) |
| Write a 1 MB BLOB, commit | **5.66** (5.35 – 32.3) | **5.36** (5.35 – 5.64) | **2.74** (2.51 – 2.84) | **14.0** (2.78 – 14.5) | **2.40** (2.10 – 2.57) | **3.43** (2.67 – 3.49) | **57.3** (23.6 – 142) |
| Read a 1 MB BLOB | **15.0** (14.6 – 15.4) | **7.78** (7.66 – 8.36) | **6.68** (6.44 – 6.74) | **10.4** (8.08 – 11.0) | **7.03** (6.37 – 7.42) | **6.21** (5.86 – 7.57) | **20.1** (11.1 – 36.0) |
| Write a 10 MB BLOB, commit | **121** (62.3 – 175) | **43.4** (43.0 – 43.6) | **19.3** (18.7 – 26.1) | **99.3** (87.2 – 127) | **17.6** (16.4 – 18.7) | **22.8** (20.1 – 23.5) | **229** (221 – 405) |
| Read a 10 MB BLOB | **165** (69.1 – 246) | **114** (87.0 – 174) | **74.8** (69.0 – 83.5) | **70.0** (68.6 – 71.4) | **68.2** (66.0 – 71.4) | **110** (74.0 – 142) | **78.4** (77.0 – 110) |
| Fetch 10,000 rows of INT128, DECFLOAT(34), TIMESTAMP WITH TIME ZONE | **42.2** (31.4 – 97.0) | **60.8** (50.4 – 94.8) | **131** (56.7 – 215) | **56.8** (56.0 – 56.8) | **54.5** (54.0 – 55.1) | **31.5** (31.3 – 32.4) | **58.3** (56.8 – 363) |

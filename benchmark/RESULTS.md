# Benchmark results

Written by `benchmark/report.php` from the files in `benchmark/results/`. Do not edit; run `benchmark/run.sh` again.

- Machine: Intel(R) Core(TM) i7-9700K CPU @ 3.60GHz, 8 cores, 15.6 GB of memory visible to the containers, Linux 6.18.58.1-microsoft-standard-WSL2 (x86_64).
- PHP: 8.6.1 ZTS, Linux. Client and server each run in a Docker container on the same host, connected over a Docker bridge network (TCP).
- Measured on 2026-12-20 (UTC).
- The machine was not idle: its 1-minute load average when the runs started was between 4.5 and 8.5 (8 cores), from other work on the same host. Expect the ranges to be wider than on a quiet machine.
- Every test runs once as a warm-up and then 5 times (3 times if the warm-up took more than 5 seconds). The tables show the median, and the fastest and slowest run in brackets.
- Wall time is what a program waits. Client CPU time is user + system time of the PHP process only; the rest of the wall time is the server and the network.

## LI-V3.0.14.33856 Firebird 3.0

| Driver | Version | Protocol | Wire encryption | Authentication |
|---|---|---|---|---|
| pdo_firebird | pdo_firebird 8.6.1, client library LI-V6.3.4.1812 Firebird 5.0 | P15 | not reported by this server | Srp |
| php-firebird | php-firebird (interbase extension) 6.1.1 | P15 | not reported by this server | Srp |
| pure, PDO API | firebird-pure 0.1.0 (FirebirdPure\PDO), ext-gmp | P15 | not reported by this server | Srp |
| pure, ibase API | firebird-pure 0.1.0 (ibase_* functions), ext-gmp | P15 | not reported by this server | Srp |
| pure, no wrapper | firebird-pure 0.1.0 (FirebirdPure\Connection), ext-gmp | P15 | not reported by this server | Srp |
| pure, PDO API, JIT | firebird-pure 0.1.0 (FirebirdPure\PDO), ext-gmp, opcache JIT (tracing) | P15 | not reported by this server | Srp |

### Wall time, milliseconds

| Test | pdo_firebird | php-firebird | pure, PDO API | pure, ibase API | pure, no wrapper | pure, PDO API, JIT |
|---|---:|---:|---:|---:|---:|---:|
| Connect, attach, detach | **10.2** (9.79 – 12.7) | **9.52** (9.26 – 10.2) | **6.28** (5.56 – 6.38) | **6.60** (6.41 – 8.28) | **14.2** (10.4 – 15.6) | **7.24** (6.73 – 8.90) |
| 1,000 × SELECT 1 FROM RDB\$DATABASE, a new statement each time | **354** (345 – 389) | **547** (529 – 656) | **607** (485 – 814) | **538** (463 – 1,028) | **414** (380 – 573) | **439** (415 – 464) |
| 1,000 × one prepared SELECT with a parameter | **199** (170 – 248) | **178** (166 – 185) | **186** (179 – 253) | **179** (132 – 218) | **113** (106 – 207) | **167** (160 – 173) |
| Insert 5,000 rows, 9 parameters, one prepared statement, commit | **1,667** (1,576 – 1,806) | **1,602** (1,577 – 1,698) | **1,208** (1,110 – 1,302) | **1,565** (1,236 – 2,565) | **1,244** (1,080 – 2,059) | **1,015** (997 – 1,217) |
| Fetch 10,000 rows, 8 columns of mixed types | **36.9** (33.9 – 53.6) | **49.7** (45.5 – 50.9) | **106** (105 – 108) | **111** (108 – 117) | **109** (103 – 113) | **60.1** (57.8 – 64.6) |
| Fetch 100,000 rows, 8 columns of mixed types | **337** (334 – 341) | **490** (465 – 599) | **1,058** (1,002 – 1,156) | **1,095** (1,065 – 1,153) | **1,164** (1,070 – 1,222) | **588** (578 – 694) |
| Write a 1 MB BLOB, commit | **326** (300 – 492) | **224** (212 – 247) | **296** (292 – 406) | **322** (286 – 369) | **291** (289 – 314) | **246** (244 – 247) |
| Read a 1 MB BLOB | **15.2** (15.0 – 15.9) | **12.3** (11.2 – 14.4) | **88.5** (82.4 – 108) | **86.0** (85.5 – 89.0) | **86.7** (83.3 – 91.7) | **37.1** (36.4 – 38.0) |
| Write a 10 MB BLOB, commit | **2,248** (2,076 – 3,713) | **2,135** (2,071 – 2,309) | **2,645** (2,545 – 2,793) | **2,761** (2,622 – 2,939) | **2,720** (2,618 – 2,864) | **2,327** (2,136 – 4,586) |
| Read a 10 MB BLOB | **115** (104 – 150) | **97.0** (92.8 – 268) | **930** (855 – 996) | **976** (863 – 1,275) | **851** (829 – 855) | **379** (344 – 421) |

### Client CPU time, milliseconds

| Test | pdo_firebird | php-firebird | pure, PDO API | pure, ibase API | pure, no wrapper | pure, PDO API, JIT |
|---|---:|---:|---:|---:|---:|---:|
| Connect, attach, detach | **3.53** (3.27 – 3.81) | **3.62** (3.49 – 3.72) | **1.05** (1.01 – 1.11) | **1.26** (1.19 – 1.32) | **1.47** (1.05 – 3.49) | **1.67** (1.35 – 2.17) |
| 1,000 × SELECT 1 FROM RDB\$DATABASE, a new statement each time | **126** (119 – 136) | **195** (187 – 237) | **211** (178 – 290) | **195** (166 – 368) | **137** (129 – 174) | **136** (128 – 155) |
| 1,000 × one prepared SELECT with a parameter | **64.5** (57.3 – 80.4) | **59.2** (56.9 – 63.1) | **76.2** (73.5 – 94.0) | **67.7** (61.0 – 80.7) | **52.9** (47.7 – 60.4) | **57.4** (54.9 – 58.5) |
| Insert 5,000 rows, 9 parameters, one prepared statement, commit | **472** (452 – 497) | **481** (479 – 545) | **455** (410 – 458) | **523** (481 – 885) | **465** (422 – 730) | **310** (309 – 372) |
| Fetch 10,000 rows, 8 columns of mixed types | **30.6** (27.7 – 31.4) | **42.0** (39.5 – 43.3) | **97.0** (92.8 – 97.4) | **96.5** (92.6 – 101) | **96.8** (92.6 – 102) | **51.5** (49.3 – 55.7) |
| Fetch 100,000 rows, 8 columns of mixed types | **304** (303 – 314) | **462** (420 – 528) | **971** (920 – 1,047) | **964** (946 – 1,001) | **1,050** (981 – 1,069) | **521** (513 – 598) |
| Write a 1 MB BLOB, commit | **5.16** (4.78 – 6.81) | **6.18** (5.52 – 6.55) | **73.1** (68.0 – 76.9) | **72.9** (69.8 – 80.0) | **74.9** (71.6 – 99.4) | **26.2** (25.8 – 28.5) |
| Read a 1 MB BLOB | **7.89** (7.85 – 8.56) | **7.21** (7.08 – 7.77) | **77.0** (72.9 – 91.4) | **75.4** (73.9 – 76.3) | **76.5** (73.1 – 79.4) | **29.9** (29.5 – 30.9) |
| Write a 10 MB BLOB, commit | **42.0** (41.7 – 42.9) | **41.9** (38.2 – 43.0) | **695** (685 – 810) | **725** (698 – 864) | **746** (715 – 776) | **270** (264 – 279) |
| Read a 10 MB BLOB | **81.6** (74.8 – 104) | **69.5** (66.0 – 138) | **808** (757 – 860) | **864** (775 – 1,092) | **762** (748 – 766) | **317** (289 – 349) |

## LI-V4.0.7.3271 Firebird 4.0

| Driver | Version | Protocol | Wire encryption | Authentication |
|---|---|---|---|---|
| pdo_firebird | pdo_firebird 8.6.1, client library LI-V6.3.4.1812 Firebird 5.0 | P17 | ChaCha64 | Srp256 |
| php-firebird | php-firebird (interbase extension) 6.1.1 | P17 | ChaCha64 | Srp256 |
| pure, PDO API | firebird-pure 0.1.0 (FirebirdPure\PDO), ext-gmp | P17 | ChaCha64 | Srp256 |
| pure, ibase API | firebird-pure 0.1.0 (ibase_* functions), ext-gmp | P17 | ChaCha64 | Srp256 |
| pure, no wrapper | firebird-pure 0.1.0 (FirebirdPure\Connection), ext-gmp | P17 | ChaCha64 | Srp256 |
| pure, PDO API, JIT | firebird-pure 0.1.0 (FirebirdPure\PDO), ext-gmp, opcache JIT (tracing) | P17 | ChaCha64 | Srp256 |

### Wall time, milliseconds

| Test | pdo_firebird | php-firebird | pure, PDO API | pure, ibase API | pure, no wrapper | pure, PDO API, JIT |
|---|---:|---:|---:|---:|---:|---:|
| Connect, attach, detach | **13.1** (10.1 – 15.8) | **11.9** (10.2 – 19.4) | **7.98** (7.62 – 17.4) | **8.00** (7.81 – 8.75) | **19.5** (16.5 – 32.2) | **8.14** (7.77 – 8.80) |
| 1,000 × SELECT 1 FROM RDB\$DATABASE, a new statement each time | **343** (338 – 365) | **473** (438 – 626) | **437** (402 – 441) | **444** (408 – 455) | **386** (361 – 397) | **397** (365 – 476) |
| 1,000 × one prepared SELECT with a parameter | **162** (161 – 215) | **157** (154 – 159) | **164** (149 – 184) | **183** (182 – 190) | **225** (191 – 237) | **171** (158 – 175) |
| Insert 5,000 rows, 9 parameters, one prepared statement, commit | **1,559** (1,545 – 1,679) | **1,534** (1,504 – 1,603) | **1,131** (1,119 – 1,207) | **1,198** (998 – 1,254) | **1,091** (1,018 – 1,372) | **1,016** (968 – 1,175) |
| Fetch 10,000 rows, 8 columns of mixed types | **37.8** (37.7 – 38.6) | **45.8** (44.8 – 56.3) | **43.1** (41.8 – 48.8) | **40.2** (39.2 – 43.4) | **34.4** (33.2 – 35.1) | **34.7** (32.7 – 35.9) |
| Fetch 100,000 rows, 8 columns of mixed types | **350** (341 – 355) | **476** (460 – 482) | **445** (365 – 731) | **359** (344 – 411) | **295** (287 – 411) | **310** (302 – 341) |
| Write a 1 MB BLOB, commit | **230** (221 – 231) | **223** (219 – 247) | **233** (221 – 286) | **228** (216 – 252) | **220** (219 – 228) | **212** (205 – 219) |
| Read a 1 MB BLOB | **14.5** (14.2 – 15.2) | **13.3** (12.3 – 14.9) | **14.2** (13.1 – 28.7) | **14.2** (13.6 – 20.4) | **14.5** (13.5 – 18.3) | **14.8** (14.2 – 69.7) |
| Write a 10 MB BLOB, commit | **2,275** (2,050 – 2,435) | **2,249** (2,143 – 2,506) | **2,182** (2,148 – 2,571) | **2,079** (2,062 – 2,171) | **2,047** (2,006 – 2,085) | **2,052** (2,038 – 2,097) |
| Read a 10 MB BLOB | **117** (109 – 170) | **103** (101 – 109) | **133** (128 – 190) | **126** (121 – 167) | **128** (125 – 132) | **136** (132 – 177) |
| Fetch 10,000 rows of INT128, DECFLOAT(34), TIMESTAMP WITH TIME ZONE | **38.1** (35.9 – 43.8) | **45.9** (43.8 – 57.7) | **117** (107 – 124) | **124** (114 – 134) | **70.5** (69.3 – 73.1) | **44.6** (44.2 – 53.6) |

### Client CPU time, milliseconds

| Test | pdo_firebird | php-firebird | pure, PDO API | pure, ibase API | pure, no wrapper | pure, PDO API, JIT |
|---|---:|---:|---:|---:|---:|---:|
| Connect, attach, detach | **2.80** (2.46 – 3.25) | **3.11** (2.61 – 10.1) | **1.15** (1.05 – 1.41) | **1.21** (1.17 – 1.28) | **1.12** (1.10 – 1.53) | **1.34** (1.22 – 2.01) |
| 1,000 × SELECT 1 FROM RDB\$DATABASE, a new statement each time | **123** (122 – 128) | **169** (149 – 235) | **136** (124 – 161) | **163** (154 – 164) | **122** (118 – 123) | **141** (131 – 155) |
| 1,000 × one prepared SELECT with a parameter | **55.1** (52.8 – 69.2) | **52.8** (51.8 – 54.2) | **72.3** (67.6 – 80.1) | **72.8** (69.4 – 77.5) | **80.0** (61.3 – 104) | **61.3** (60.2 – 65.1) |
| Insert 5,000 rows, 9 parameters, one prepared statement, commit | **461** (457 – 528) | **481** (471 – 489) | **384** (381 – 423) | **393** (351 – 412) | **366** (338 – 390) | **309** (299 – 353) |
| Fetch 10,000 rows, 8 columns of mixed types | **31.3** (30.6 – 31.8) | **41.1** (39.4 – 51.2) | **35.4** (35.3 – 41.9) | **32.1** (30.7 – 33.6) | **27.1** (26.8 – 28.7) | **27.9** (27.2 – 29.2) |
| Fetch 100,000 rows, 8 columns of mixed types | **324** (314 – 326) | **446** (429 – 447) | **378** (322 – 634) | **299** (294 – 338) | **259** (251 – 361) | **271** (266 – 291) |
| Write a 1 MB BLOB, commit | **5.40** (5.06 – 5.76) | **5.40** (5.20 – 5.89) | **2.65** (2.32 – 3.33) | **3.26** (2.34 – 3.52) | **3.07** (2.23 – 3.21) | **3.13** (2.86 – 3.93) |
| Read a 1 MB BLOB | **7.66** (7.55 – 8.00) | **8.13** (7.98 – 8.53) | **7.67** (7.33 – 12.0) | **7.72** (7.55 – 12.5) | **7.84** (7.65 – 10.4) | **7.56** (7.42 – 41.2) |
| Write a 10 MB BLOB, commit | **45.2** (41.7 – 46.5) | **44.3** (43.0 – 44.7) | **25.9** (16.6 – 32.3) | **25.2** (22.4 – 33.6) | **26.6** (23.3 – 29.2) | **23.7** (15.9 – 25.5) |
| Read a 10 MB BLOB | **81.4** (76.2 – 109) | **74.0** (71.4 – 82.2) | **74.3** (67.3 – 78.8) | **82.7** (78.9 – 90.3) | **79.7** (78.3 – 82.4) | **82.4** (78.1 – 84.2) |
| Fetch 10,000 rows of INT128, DECFLOAT(34), TIMESTAMP WITH TIME ZONE | **28.9** (28.2 – 35.0) | **39.9** (38.5 – 48.5) | **74.9** (69.7 – 84.1) | **77.9** (75.3 – 89.8) | **61.4** (60.1 – 63.7) | **36.5** (36.3 – 37.0) |

## LI-V5.0.4.1812 Firebird 5.0

| Driver | Version | Protocol | Wire encryption | Authentication |
|---|---|---|---|---|
| pdo_firebird | pdo_firebird 8.6.1, client library LI-V6.3.4.1812 Firebird 5.0 | P19 | ChaCha64 | Srp256 |
| php-firebird | php-firebird (interbase extension) 6.1.1 | P19 | ChaCha64 | Srp256 |
| pure, PDO API | firebird-pure 0.1.0 (FirebirdPure\PDO), ext-gmp | P17 | ChaCha64 | Srp256 |
| pure, ibase API | firebird-pure 0.1.0 (ibase_* functions), ext-gmp | P17 | ChaCha64 | Srp256 |
| pure, no wrapper | firebird-pure 0.1.0 (FirebirdPure\Connection), ext-gmp | P17 | ChaCha64 | Srp256 |
| pure, PDO API, JIT | firebird-pure 0.1.0 (FirebirdPure\PDO), ext-gmp, opcache JIT (tracing) | P17 | ChaCha64 | Srp256 |

### Wall time, milliseconds

| Test | pdo_firebird | php-firebird | pure, PDO API | pure, ibase API | pure, no wrapper | pure, PDO API, JIT |
|---|---:|---:|---:|---:|---:|---:|
| Connect, attach, detach | **11.7** (10.5 – 12.0) | **9.11** (8.51 – 9.30) | **6.50** (6.13 – 6.73) | **6.57** (6.36 – 8.17) | **8.19** (7.51 – 9.52) | **7.12** (6.79 – 7.65) |
| 1,000 × SELECT 1 FROM RDB\$DATABASE, a new statement each time | **310** (304 – 337) | **456** (447 – 559) | **393** (388 – 472) | **403** (398 – 518) | **388** (379 – 412) | **409** (384 – 453) |
| 1,000 × one prepared SELECT with a parameter | **167** (103 – 270) | **163** (156 – 165) | **169** (166 – 172) | **178** (165 – 192) | **168** (160 – 174) | **159** (154 – 182) |
| Insert 5,000 rows, 9 parameters, one prepared statement, commit | **1,366** (1,092 – 1,695) | **1,494** (1,192 – 1,602) | **1,014** (1,000 – 1,143) | **1,154** (1,028 – 1,309) | **1,036** (998 – 1,119) | **965** (940 – 984) |
| Fetch 10,000 rows, 8 columns of mixed types | **46.0** (43.0 – 56.4) | **50.0** (45.9 – 54.6) | **37.9** (33.1 – 39.3) | **39.6** (35.6 – 51.0) | **35.3** (31.7 – 37.4) | **31.7** (30.9 – 33.0) |
| Fetch 100,000 rows, 8 columns of mixed types | **358** (344 – 389) | **450** (441 – 453) | **339** (328 – 346) | **354** (313 – 387) | **273** (270 – 288) | **273** (269 – 279) |
| Write a 1 MB BLOB, commit | **233** (216 – 447) | **260** (215 – 335) | **214** (206 – 293) | **220** (212 – 276) | **219** (210 – 227) | **218** (209 – 224) |
| Read a 1 MB BLOB | **13.9** (13.4 – 15.3) | **13.6** (11.9 – 13.9) | **13.3** (12.1 – 14.5) | **12.9** (11.0 – 13.8) | **15.0** (13.6 – 21.3) | **13.4** (12.0 – 13.7) |
| Write a 10 MB BLOB, commit | **2,078** (2,042 – 2,110) | **2,098** (2,035 – 2,194) | **2,033** (2,008 – 2,127) | **2,033** (2,017 – 2,038) | **2,052** (1,999 – 2,133) | **2,053** (2,031 – 2,797) |
| Read a 10 MB BLOB | **104** (98.2 – 108) | **99.8** (99.3 – 107) | **125** (119 – 129) | **126** (120 – 130) | **112** (109 – 116) | **120** (120 – 126) |
| Fetch 10,000 rows of INT128, DECFLOAT(34), TIMESTAMP WITH TIME ZONE | **34.6** (33.6 – 36.5) | **45.6** (44.3 – 47.4) | **74.0** (72.0 – 88.8) | **71.3** (68.0 – 71.6) | **65.4** (62.0 – 66.1) | **44.2** (41.5 – 44.7) |

### Client CPU time, milliseconds

| Test | pdo_firebird | php-firebird | pure, PDO API | pure, ibase API | pure, no wrapper | pure, PDO API, JIT |
|---|---:|---:|---:|---:|---:|---:|
| Connect, attach, detach | **2.76** (2.66 – 2.81) | **2.41** (2.34 – 2.59) | **0.89** (0.83 – 0.91) | **0.88** (0.81 – 1.01) | **1.18** (1.12 – 1.42) | **1.07** (0.93 – 1.56) |
| 1,000 × SELECT 1 FROM RDB\$DATABASE, a new statement each time | **125** (121 – 130) | **173** (168 – 202) | **150** (147 – 178) | **155** (151 – 191) | **144** (138 – 154) | **143** (130 – 154) |
| 1,000 × one prepared SELECT with a parameter | **55.3** (35.0 – 116) | **54.0** (51.1 – 55.0) | **64.9** (63.5 – 67.9) | **70.5** (66.6 – 78.4) | **65.2** (62.3 – 68.0) | **56.0** (53.4 – 64.1) |
| Insert 5,000 rows, 9 parameters, one prepared statement, commit | **336** (302 – 360) | **460** (356 – 494) | **339** (334 – 396) | **370** (333 – 448) | **346** (326 – 355) | **280** (276 – 290) |
| Fetch 10,000 rows, 8 columns of mixed types | **32.1** (31.6 – 34.5) | **42.0** (40.5 – 45.8) | **31.9** (28.1 – 32.1) | **31.6** (29.4 – 40.2) | **27.4** (24.8 – 29.5) | **25.1** (24.6 – 26.5) |
| Fetch 100,000 rows, 8 columns of mixed types | **328** (318 – 354) | **415** (414 – 419) | **301** (294 – 309) | **305** (276 – 329) | **237** (237 – 252) | **241** (238 – 247) |
| Write a 1 MB BLOB, commit | **6.28** (5.65 – 7.95) | **6.62** (5.73 – 7.27) | **2.57** (2.28 – 3.07) | **2.64** (2.16 – 3.31) | **2.76** (2.23 – 2.92) | **2.66** (2.46 – 4.32) |
| Read a 1 MB BLOB | **7.32** (7.18 – 8.09) | **7.84** (7.58 – 8.23) | **6.73** (6.49 – 7.01) | **6.79** (6.12 – 7.07) | **8.42** (7.44 – 10.9) | **6.59** (6.34 – 7.52) |
| Write a 10 MB BLOB, commit | **42.8** (41.2 – 46.3) | **41.2** (40.7 – 47.5) | **17.4** (12.0 – 19.7) | **18.5** (17.3 – 21.0) | **21.9** (20.3 – 24.4) | **19.8** (12.9 – 20.8) |
| Read a 10 MB BLOB | **71.3** (70.0 – 71.5) | **70.8** (68.1 – 73.6) | **78.2** (73.7 – 81.9) | **77.7** (73.5 – 78.3) | **71.7** (69.5 – 74.9) | **74.7** (73.5 – 75.3) |
| Fetch 10,000 rows of INT128, DECFLOAT(34), TIMESTAMP WITH TIME ZONE | **25.9** (25.1 – 27.7) | **37.7** (37.2 – 39.1) | **63.7** (62.8 – 73.8) | **61.2** (59.4 – 62.4) | **57.8** (54.9 – 58.2) | **35.4** (33.5 – 35.8) |

## LI-T6.0.0.2610 Firebird 6.0 ab8ca77

| Driver | Version | Protocol | Wire encryption | Authentication |
|---|---|---|---|---|
| pdo_firebird | pdo_firebird 8.6.1, client library LI-V6.3.4.1812 Firebird 5.0 | P19 | ChaCha64 | Srp256 |
| php-firebird | php-firebird (interbase extension) 6.1.1 | P19 | ChaCha64 | Srp256 |
| pure, PDO API | firebird-pure 0.1.0 (FirebirdPure\PDO), ext-gmp | P17 | ChaCha64 | Srp256 |
| pure, ibase API | firebird-pure 0.1.0 (ibase_* functions), ext-gmp | P17 | ChaCha64 | Srp256 |
| pure, no wrapper | firebird-pure 0.1.0 (FirebirdPure\Connection), ext-gmp | P17 | ChaCha64 | Srp256 |
| pure, PDO API, JIT | firebird-pure 0.1.0 (FirebirdPure\PDO), ext-gmp, opcache JIT (tracing) | P17 | ChaCha64 | Srp256 |

### Wall time, milliseconds

| Test | pdo_firebird | php-firebird | pure, PDO API | pure, ibase API | pure, no wrapper | pure, PDO API, JIT |
|---|---:|---:|---:|---:|---:|---:|
| Connect, attach, detach | **10.2** (8.54 – 10.3) | **7.59** (6.93 – 8.79) | **5.61** (5.49 – 5.71) | **5.85** (5.66 – 6.98) | **6.03** (5.53 – 6.35) | **5.32** (4.91 – 5.85) |
| 1,000 × SELECT 1 FROM RDB\$DATABASE, a new statement each time | **312** (296 – 509) | **410** (400 – 425) | **432** (417 – 465) | **417** (410 – 472) | **348** (303 – 384) | **285** (264 – 430) |
| 1,000 × one prepared SELECT with a parameter | **157** (153 – 164) | **151** (147 – 163) | **177** (170 – 185) | **185** (180 – 218) | **117** (114 – 131) | **106** (91.8 – 125) |
| Insert 5,000 rows, 9 parameters, one prepared statement, commit | **1,708** (1,670 – 1,730) | **1,678** (1,668 – 1,775) | **1,338** (1,226 – 1,448) | **1,271** (1,238 – 1,413) | **1,195** (1,072 – 1,519) | **1,191** (1,058 – 1,284) |
| Fetch 10,000 rows, 8 columns of mixed types | **38.5** (36.1 – 39.5) | **46.1** (44.6 – 48.6) | **43.2** (42.9 – 44.5) | **38.6** (35.7 – 57.1) | **55.2** (51.5 – 78.2) | **42.9** (36.7 – 53.3) |
| Fetch 100,000 rows, 8 columns of mixed types | **337** (323 – 344) | **438** (434 – 443) | **399** (391 – 403) | **315** (305 – 321) | **400** (389 – 436) | **412** (363 – 453) |
| Write a 1 MB BLOB, commit | **504** (493 – 523) | **496** (489 – 568) | **495** (476 – 592) | **484** (475 – 589) | **842** (724 – 1,017) | **670** (647 – 877) |
| Read a 1 MB BLOB | **15.1** (14.5 – 16.0) | **13.9** (12.0 – 14.3) | **14.6** (13.6 – 14.7) | **14.3** (13.8 – 15.6) | **16.3** (13.7 – 24.2) | **16.2** (14.8 – 17.3) |
| Write a 10 MB BLOB, commit | **4,722** (4,686 – 4,795) | **5,224** (4,971 – 5,454) | **5,117** (4,817 – 7,010) | **5,841** (4,730 – 9,512) | **9,263** (8,358 – 10,011) | **6,629** (6,562 – 6,765) |
| Read a 10 MB BLOB | **102** (98.9 – 108) | **175** (121 – 606) | **127** (126 – 136) | **130** (115 – 240) | **126** (125 – 137) | **124** (116 – 136) |
| Fetch 10,000 rows of INT128, DECFLOAT(34), TIMESTAMP WITH TIME ZONE | **36.6** (34.1 – 36.7) | **61.0** (54.7 – 76.8) | **72.1** (71.4 – 73.9) | **70.1** (63.7 – 71.9) | **76.2** (72.6 – 79.6) | **62.9** (56.7 – 72.3) |

### Client CPU time, milliseconds

| Test | pdo_firebird | php-firebird | pure, PDO API | pure, ibase API | pure, no wrapper | pure, PDO API, JIT |
|---|---:|---:|---:|---:|---:|---:|
| Connect, attach, detach | **2.78** (2.69 – 2.85) | **2.39** (2.29 – 2.47) | **1.03** (1.00 – 1.04) | **1.10** (1.02 – 1.20) | **1.01** (0.82 – 1.04) | **0.89** (0.82 – 1.51) |
| 1,000 × SELECT 1 FROM RDB\$DATABASE, a new statement each time | **124** (119 – 215) | **155** (153 – 162) | **167** (160 – 171) | **155** (152 – 189) | **118** (108 – 132) | **93.5** (87.9 – 152) |
| 1,000 × one prepared SELECT with a parameter | **51.9** (51.5 – 54.5) | **50.2** (49.1 – 53.2) | **69.9** (67.1 – 73.2) | **72.1** (69.6 – 81.4) | **46.1** (44.5 – 48.1) | **39.3** (35.3 – 44.8) |
| Insert 5,000 rows, 9 parameters, one prepared statement, commit | **444** (443 – 461) | **456** (447 – 487) | **359** (335 – 409) | **350** (343 – 433) | **248** (228 – 377) | **216** (196 – 225) |
| Fetch 10,000 rows, 8 columns of mixed types | **30.6** (28.4 – 31.7) | **39.1** (38.0 – 41.2) | **35.5** (33.9 – 36.1) | **30.8** (30.1 – 47.5) | **34.0** (29.0 – 36.5) | **31.9** (29.4 – 35.8) |
| Fetch 100,000 rows, 8 columns of mixed types | **302** (291 – 310) | **396** (393 – 401) | **342** (341 – 347) | **277** (269 – 282) | **283** (277 – 308) | **304** (287 – 312) |
| Write a 1 MB BLOB, commit | **5.52** (5.42 – 6.35) | **5.47** (5.27 – 8.65) | **3.10** (2.48 – 3.36) | **2.79** (2.40 – 4.08) | **2.43** (2.32 – 2.97) | **3.81** (2.92 – 6.76) |
| Read a 1 MB BLOB | **7.76** (7.23 – 8.06) | **8.21** (7.61 – 8.82) | **7.53** (7.40 – 7.92) | **7.60** (6.84 – 7.98) | **7.11** (6.53 – 7.82) | **6.47** (6.18 – 7.10) |
| Write a 10 MB BLOB, commit | **44.8** (44.1 – 48.1) | **47.3** (46.1 – 60.2) | **27.9** (16.4 – 42.0) | **21.7** (18.8 – 25.0) | **23.3** (19.0 – 24.8) | **23.6** (12.6 – 34.3) |
| Read a 10 MB BLOB | **69.3** (66.9 – 73.5) | **90.4** (83.0 – 118) | **82.3** (81.9 – 89.7) | **80.7** (75.6 – 144) | **68.6** (63.8 – 74.0) | **70.7** (58.8 – 75.1) |
| Fetch 10,000 rows of INT128, DECFLOAT(34), TIMESTAMP WITH TIME ZONE | **27.4** (25.3 – 27.9) | **46.7** (43.6 – 60.4) | **63.5** (62.9 – 66.4) | **62.9** (57.5 – 63.2) | **63.1** (61.5 – 64.7) | **39.8** (36.6 – 40.8) |

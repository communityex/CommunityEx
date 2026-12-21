<?php
declare(strict_types=1);

// Generate the sample locally. No image downloads or outside accounts are needed.
function demoPrint(int $index): string {
    $palettes=[
        [0x843368,0xff8875,0xffe98e,0xae456b,0x582a63,0x221d49],
        [0x22719d,0x7de2cf,0xfff4bf,0x198792,0x1b5e74,0x153050],
        [0x201653,0x9361e5,0xffb68a,0x7845a8,0x3b277a,0x191542],
        [0x007798,0xffdda6,0xfff4cb,0x1a858b,0x126371,0x103245],
        [0x622574,0xf37269,0xffda78,0xc53c62,0x7e225a,0x36103e],
        [0x25335a,0x348dc6,0x8affec,0x2c6da9,0x234481,0x101e43],
        [0x284881,0xffad97,0xffefb6,0x69518e,0x3c3469,0x171b40],
        [0xe4513e,0xffc876,0xffedb6,0xf06c47,0xb33143,0x5a1738],
        [0x062f44,0x5ec9ae,0xffeac6,0x209394,0x085467,0x072f42]
    ];
    [$a,$b,$sun,$far,$mid,$near]=$palettes[$index];
    $im=imagecreatetruecolor(1200,800);
    $random=new Random\Randomizer(new Random\Engine\Mt19937(890+$index));
    for($y=0;$y<800;$y++) {
        $t=min(1,$y/525);
        $c=0;
        foreach([0,8,16] as $shift) $c|=(int)(((($a>>$shift)&255)*(1-$t))+(($b>>$shift)&255)*$t)<<$shift;
        imageline($im,0,$y,1199,$y,$c);
    }
    $x=[830,390,655,435,755,315,612,385,786][$index];
    $y=[303,292,336,275,276,258,294,305,334][$index];
    if($index%3===2) {
        for($i=0;$i<180;$i++) {
            $r=$random->getInt(1,5);
            imagefilledellipse($im,$random->getInt(0,1199),$random->getInt(0,520),$r,$r,0xfff4cc);
        }
        imagefilledellipse($im,$x,$y,330,330,$sun);
        imagefilledarc($im,$x+41,$y-24,277,296,32,214,$b,IMG_ARC_PIE);
        for($i=0;$i<6;$i++)imagearc($im,$x,$y,530+$i*5,80+$i*4,0,180,$sun);
        imagefilledellipse($im,1100-$x,146,60,60,$sun);
    } else {
        imagefilledellipse($im,$x,$y,248,248,$sun);
        for($i=0;$i<10;$i++){
            $l=$random->getInt(20,1190);$h=$random->getInt(88,338);
            imagefilledellipse($im,$l,$h,$random->getInt(120,360),$random->getInt(3,11),$sun);
        }
    }
    if($index%3===1) {
        imagefilledrectangle($im,0,426,1199,799,$far);
        for($j=0;$j<300;$j++) {
            $h=$random->getInt(428,799);
            $spread=(int)(($h-380)*.65);
            $l=$random->getInt(0,1199);
            imagefilledellipse($im,$l,$h,$random->getInt(8,148),$random->getInt(2,7),abs($l-$x)<$spread?$sun:$mid);
        }
        $lx=1190-$x;
        imagefilledpolygon($im,[$lx-110,525,$lx+99,525,$lx+67,548,$lx-80,548],$near);
        imagefilledpolygon($im,[$lx-4,288,$lx-4,510,$lx-94,510],$sun);
        imagefilledpolygon($im,[$lx+6,321,$lx+6,510,$lx+72,510],$near);
        for($j=0;$j<3;$j++){
            $left=$index===4?1200:0;$sign=$left?-1:1;
            imagefilledpolygon($im,[$left,360+$j*160,$left+$sign*(230+72*$j),455+$j*120,$left,455+$j*120],$near);
        }
    } else {
        foreach([$far,$mid,$near] as $j=>$color){
            $base=380+$j*147;
            $points=[-50,810];
            for($u=-50;$u<1350;$u+=100){
                $points[]=$u;
                $points[]=$base+$random->getInt(-122,74);
            }
            array_push($points,1350,810);
            imagefilledpolygon($im,$points,$color);
        }
        if($index%3===0) {
            for($n=0;$n<60;$n++){
                $l=$random->getInt(0,1199);$h=$random->getInt(45,168)+(int)(abs($l-580)*.20);
                for($j=0;$j<4;$j++){
                    $top=740-$h+(int)($h*$j/6);$w=(int)($h*(.09+$j*.03));
                    imagefilledpolygon($im,[$l,$top,$l-$w,$top+(int)($h*.55),$l+$w,$top+(int)($h*.55)],$near);
                }
            }
        }
    }
    ob_start();
    imagepng($im,null,7);
    return ob_get_clean();
}

function demoArtCollections(): array {
    return [
        ['Above the tree line','Mountain silhouettes at the edges of the day.',['The last light on the pines','Dawn in the valley','Blue hour on the ridge']],
        ['Tidal waters','Small boats on three different seas.',['Sailing into a turquoise bay','A crimson evening at sea','Crossing the amber strait']],
        ['Distant worlds','An imagined sky from a rocky shore.',['Violet horizon','A ring of ice','Orbit above the green sea']]
    ];
}
function demoAlbums(): void {
    require_once __DIR__.'/Gallery.php';
    if (!galleryGdReady()) return;
    $collections=demoArtCollections();
    $albums=[];
    foreach ($collections as [$title,$description]) $albums[]=stageGalleryAlbum($title,$description);
    for ($i=0;$i<9;$i++) {
        stageGalleryImage($albums[$i%3],demoPrint($i),$collections[$i%3][2][intdiv($i,3)],null,time()-(8-$i)*3600);
    }
    foreach($albums as $id) query("UPDATE gallery_albums SET archived=0,access='public' WHERE id=?",[$id]);
}

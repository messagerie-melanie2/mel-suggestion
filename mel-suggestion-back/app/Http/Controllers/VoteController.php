<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\Vote;
use App\Support\CurrentUser;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Crypt;

class VoteController extends Controller
{  
  // /**
  //  * Display a listing of the votes.
  //  *
  //  * @return \Illuminate\Http\Response
  //  */
  // public function index()
  // {
  //   $votes = Vote::all();

  //   return response()->json($votes);
  // }

  /**
   * Store a newly vote in storage.
   *
   * @param  Illuminate\Contracts\Session\Session $session
   * @param  \Illuminate\Http\Request  $request
   * 
   * @return \Illuminate\Http\Response
   */
  public function store(Request $request, Session $session)
  {
    $user = CurrentUser::get();
    
    $request->validate([
      'suggestion_id' => 'required'
    ]);

    if (Config::get('app.suggestion_anonymize') === true) {
      $user_email = isset($user->sub) ? $user->sub : $user->email;
    } else {
      $user_email = $user->email;
    }

    $newVote = new Vote([
      'user_email' => $user_email,
      'suggestion_id' => $request->get('suggestion_id'),
      'type' => $request->get('type'),
    ]);

    $newVote->save();

    return response()->json($newVote);
  }

  /**
   * update an existing vote in storage.
   *
   * @param  \Illuminate\Http\Request  $request
   * @param  int  $id
   * @return \Illuminate\Http\Response
   */
  public function update(Request $request, $id)
  {
    $user = CurrentUser::get();
    $vote = Vote::findOrFail($id);

    abort_unless(CurrentUser::ownsVote($user, $vote), 403);
    $vote->type = $request->get('type');
    $vote->save();

    return response()->json($vote);
  }

  /**
   * Remove the specified vote from storage.
   *
   * @param  int  $id
   * @return \Illuminate\Http\Response
   */
  public function destroy($id)
  {
    $user = CurrentUser::get();
    $vote = Vote::findOrFail($id);
    abort_unless(CurrentUser::ownsVote($user, $vote), 403);
    $vote->delete();

    return response()->json("destroyed");
  }
}
